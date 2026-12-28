<?php

/**
 * @file plugins/generic/bulkGalleyAssets/classes/AssetsManager.php
 *
 * @class AssetsManager
 *
 * @brief What the "Add images and styles" window can do with a galley.
 *
 * Shared by OJS 3.3 and 3.5: it must run on PHP 7.3 and must not use OJS classes. The only
 * thing it uses from OJS is the function __(), which is the same in both. The caller must
 * have checked that the user may change the galley's file.
 */

namespace APP\plugins\generic\bulkGalleyAssets\classes;

class AssetsManager
{
    /** Limits for one ZIP, so that a small upload can't fill the server's disk */
    private const ZIP_MAX_FILES = 500;
    private const ZIP_MAX_UNPACKED_MB = 200;

    /** @var GalleyStore */
    private $store;

    public function __construct(GalleyStore $store)
    {
        $this->store = $store;
    }

    /**
     * List the files that the galley refers to but that are not attached to it.
     */
    public function checkFiles(): array
    {
        $names = [];
        $stylesheets = [];
        foreach ($this->store->getAttachedFiles() as $file) {
            $names[] = $file['name'];
            if ($file['mimeType'] === 'text/css' || preg_match('/\.css$/i', $file['name'])) {
                $stylesheets[$file['name']] = $this->store->readAttachedFile($file['id']);
            }
        }

        $checker = new ReferenceChecker(
            $this->store->readGalley(),
            $this->store->isHtml(),
            $this->store->connectsCssUrls()
        );
        $result = $checker->check($names, $stylesheets);

        $problems = [];
        foreach ($result['problems'] as $problem => $files) {
            $problems[] = [
                'message' => __("plugins.generic.bulkGalleyAssets.problem.{$problem}"),
                'files' => $files,
            ];
        }
        return [
            'attachedCount' => count($names),
            'warning' => $this->store->getWarning(),
            'extensions' => array_merge(FileChecker::extensions(), ['zip']),
            'maxFileSize' => self::maxFileSize(),
            'missing' => $result['missing'],
            'problems' => $problems,
        ];
    }

    /**
     * Check one uploaded file, or the files in a ZIP, and keep what can be used as
     * temporary files. This doesn't change the galley.
     *
     * @param string $field The name of the upload in the request
     *
     * @throws AssetsException
     */
    public function uploadFile(string $field): array
    {
        $upload = $_FILES[$field] ?? [];
        if (!is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            $isTooLarge = in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            throw self::error($isTooLarge ? 'file.size' : 'file.failed');
        }
        $path = $upload['tmp_name'];
        $name = $upload['name'];
        if (FileChecker::extension($name) === 'zip') {
            return $this->uploadZip($path);
        }

        // Check before OJS stores the file, because OJS shortens long names.
        $problem = FileChecker::check($path, $name);
        if ($problem) {
            throw self::error("file.{$problem}");
        }
        $target = $this->findTarget($name, $this->getAttachedIds($name));
        if (isset($target['error'])) {
            throw self::error($target['error']);
        }
        $temporaryFileId = $this->store->keepUpload($field);
        if (!$temporaryFileId) {
            throw self::error('file.failed');
        }
        return ['files' => [[
            'name' => $name,
            'temporaryFileId' => $temporaryFileId,
            'replaceFileId' => $target['replaceFileId'],
        ]]];
    }

    /**
     * Attach one temporary file to the galley, or replace the attached file with the same name.
     *
     * @param int $replaceFileId The attached file to replace, or 0. The caller must have
     *   checked that the user may change it.
     *
     * @throws AssetsException
     */
    public function attachFile(int $temporaryFileId, int $replaceFileId): void
    {
        $temporaryFile = $this->store->getTemporaryFile($temporaryFileId);
        if (!$temporaryFile || !is_file($temporaryFile['path'])) {
            throw self::error('file.failed');
        }
        // Check again: other parts of OJS also create temporary files, without these checks.
        $path = $temporaryFile['path'];
        $name = $temporaryFile['name'];
        $problem = FileChecker::check($path, $name);
        if ($problem) {
            throw self::error("file.{$problem}");
        }

        // The galley may have changed since the user chose. Never replace a file without asking.
        if ($this->getAttachedIds($name) !== ($replaceFileId ? [$replaceFileId] : [])) {
            throw self::error('file.changed');
        }
        // OJS guesses the type from the content and can take CSS or SVG for something
        // else. Browsers then refuse the file. So the store uses this type.
        $mimeType = FileChecker::mimeType($name);
        if ($replaceFileId) {
            $this->store->replace($replaceFileId, $path, $name, $mimeType);
        } elseif ($this->store->hasGenre(self::genreKey($name))) {
            $this->store->attach($path, $name, $mimeType, self::genreKey($name));
        } else {
            throw self::error('file.genre');
        }
        $this->store->deleteTemporaryFile($temporaryFileId);
    }

    /**
     * The exception for one of the error texts in the locale files.
     */
    public static function error(string $key, array $params = []): AssetsException
    {
        return new AssetsException(self::errorText($key, $params));
    }

    /**
     * Check each file in an uploaded ZIP and keep the usable ones as temporary files.
     *
     * @throws AssetsException
     */
    private function uploadZip(string $path): array
    {
        $zip = new ZipReader();
        $problem = $zip->open($path, self::ZIP_MAX_FILES);
        if ($problem) {
            throw self::error("zip.{$problem}", ['count' => self::ZIP_MAX_FILES]);
        }

        // Look at all names and sizes first, so that a ZIP that is too large leaves nothing behind.
        $maxFileSize = self::maxFileSize();
        $unpackedSize = 0;
        $results = [];
        $usable = [];
        foreach ($zip->files() as ['name' => $name, 'paths' => $paths]) {
            $problem = FileChecker::checkName($name);
            if ($problem) {
                $results[] = self::unusable($name, "file.{$problem}");
            } elseif (count($paths) > 1) {
                $results[] = self::unusable($name, 'file.sameName', ['files' => implode(', ', $paths)]);
            } elseif ($zip->size($name) > $maxFileSize) {
                $results[] = self::unusable($name, 'file.size');
            } else {
                $unpackedSize += $zip->size($name);
                $usable[] = $name;
            }
        }
        if ($unpackedSize > self::ZIP_MAX_UNPACKED_MB * 1024 * 1024) {
            throw self::error('zip.size', ['size' => self::ZIP_MAX_UNPACKED_MB . ' MB']);
        }

        $attachedIds = [];
        foreach ($this->store->getAttachedFiles() as $file) {
            $attachedIds[$file['name']][] = $file['id'];
        }
        foreach ($usable as $name) {
            $target = $this->findTarget($name, $attachedIds[$name] ?? []);
            $results[] = isset($target['error'])
                ? self::unusable($name, $target['error'])
                : $this->unpack($zip, $name, $target['replaceFileId']);
        }
        $zip->close();
        return ['files' => $results];
    }

    /**
     * Unpack one file from a ZIP, check it, and keep it as a temporary file.
     */
    private function unpack(ZipReader $zip, string $name, ?int $replaceFileId): array
    {
        $path = $this->store->createTemporaryPath();
        if (!$path) {
            return self::unusable($name, 'file.failed');
        }
        $problem = $zip->extract($name, $path) ? FileChecker::check($path, $name) : FileChecker::PROBLEM_CONTENT;
        if ($problem) {
            unlink($path);
            return self::unusable($name, "file.{$problem}");
        }
        return [
            'name' => $name,
            'temporaryFileId' => $this->store->keepTemporaryPath($path, $name, FileChecker::mimeType($name)),
            'replaceFileId' => $replaceFileId,
        ];
    }

    /**
     * Find out what happens if a file with this name is attached.
     *
     * @param int[] $attachedIds The attached files with the same name
     *
     * @return array Either 'error', or 'replaceFileId' with the ID of the attached file or null
     */
    private function findTarget(string $name, array $attachedIds): array
    {
        if (count($attachedIds) > 1) {
            return ['error' => 'file.ambiguous'];
        }
        if (!$attachedIds && !$this->store->hasGenre(self::genreKey($name))) {
            return ['error' => 'file.genre'];
        }
        return ['replaceFileId' => $attachedIds[0] ?? null];
    }

    /**
     * The IDs of the attached files with exactly this name.
     *
     * @return int[]
     */
    private function getAttachedIds(string $name): array
    {
        $ids = [];
        foreach ($this->store->getAttachedFiles() as $file) {
            if ($file['name'] === $name) {
                $ids[] = $file['id'];
            }
        }
        return $ids;
    }

    /**
     * The key of the journal's component for images or stylesheets.
     */
    private static function genreKey(string $name): string
    {
        return FileChecker::extension($name) === 'css' ? 'STYLE' : 'IMAGE';
    }

    /**
     * The answer for one file in a ZIP that can't be used.
     */
    private static function unusable(string $name, string $error, array $params = []): array
    {
        // JSON can't contain text that isn't UTF-8.
        return array_map(function (string $text): string {
            return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }, ['name' => $name, 'reason' => self::errorText($error, $params)]);
    }

    private static function errorText(string $key, array $params = []): string
    {
        return __("plugins.generic.bulkGalleyAssets.error.{$key}", $params);
    }

    /**
     * The largest upload that PHP accepts, in bytes.
     */
    private static function maxFileSize(): int
    {
        $limits = array_filter([
            self::toBytes(ini_get('upload_max_filesize')),
            // Zero means no limit.
            self::toBytes(ini_get('post_max_size')),
        ]);
        return $limits ? min($limits) : PHP_INT_MAX;
    }

    /**
     * Read a size from the PHP settings, such as 2M. PHP's own function for this needs PHP 8.2.
     */
    private static function toBytes(string $size): int
    {
        $units = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];
        return (int) $size * ($units[strtolower(substr(trim($size), -1))] ?? 1);
    }
}
