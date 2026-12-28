<?php

/**
 * @file plugins/generic/bulkGalleyAssets/classes/ZipReader.php
 *
 * @class ZipReader
 *
 * @brief List and unpack the files in an uploaded ZIP.
 *
 * Shared by OJS 3.3 and 3.5: it must run on PHP 7.3 and must not use OJS classes.
 * It never uses a path from the ZIP to write a file: the caller chooses where.
 */

namespace APP\plugins\generic\bulkGalleyAssets\classes;

class ZipReader
{
    // Reasons why the whole ZIP can't be used.
    public const PROBLEM_UNAVAILABLE = 'unavailable';
    public const PROBLEM_CONTENT = 'content';
    public const PROBLEM_ENCRYPTED = 'encrypted';
    public const PROBLEM_COUNT = 'count';
    public const PROBLEM_EMPTY = 'empty';

    /** Files that Windows and macOS add by themselves */
    private const SYSTEM_FILES = ['.ds_store', 'thumbs.db', 'desktop.ini'];

    /** @var ?\ZipArchive */
    private $zip;

    /** @var array<string, array[]> The entries of the ZIP by file name without folder */
    private $entries = [];

    /**
     * Open a ZIP and list its files.
     *
     * @return ?string One of the PROBLEM_ constants, or null if the ZIP can be used
     */
    public function open(string $path, int $maxFiles): ?string
    {
        if (!class_exists('ZipArchive')) {
            return self::PROBLEM_UNAVAILABLE;
        }
        $zip = new \ZipArchive();
        // CHECKCONS is left out: it refuses ZIPs from some common programs.
        if (!filesize($path) || $zip->open($path) !== true) {
            return self::PROBLEM_CONTENT;
        }
        $this->zip = $zip;

        $count = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if (!$entry) {
                return self::PROBLEM_CONTENT;
            }
            // Some Windows programs separate folders with a backslash.
            $folders = explode('/', str_replace('\\', '/', $entry['name']));
            $name = array_pop($folders);
            if ($name === '' || self::isSystemFile($name, $folders)) {
                continue;
            }
            if (!empty($entry['encryption_method'])) {
                return self::PROBLEM_ENCRYPTED;
            }
            if (++$count > $maxFiles) {
                return self::PROBLEM_COUNT;
            }
            // A key such as "1" would become a number, so the name is kept in the entry too.
            $entry['fileName'] = $name;
            $this->entries[$name][] = $entry;
        }
        return $count ? null : self::PROBLEM_EMPTY;
    }

    /**
     * The files in the ZIP, without their folders.
     *
     * @return array[] Each with 'name' and 'paths'. There are several paths if different
     *   folders have a file with this name.
     */
    public function files(): array
    {
        return array_map(function (array $entries): array {
            return [
                'name' => $entries[0]['fileName'],
                'paths' => array_column($entries, 'name'),
            ];
        }, array_values($this->entries));
    }

    /**
     * The unpacked size of a file. The ZIP states it, so it can be wrong.
     */
    public function size(string $name): int
    {
        return $this->entries[$name][0]['size'];
    }

    /**
     * Unpack one file. Never writes more than the stated size.
     *
     * @return bool False if the file is damaged or its stated size is wrong
     */
    public function extract(string $name, string $target): bool
    {
        $entry = $this->entries[$name][0];
        $input = @$this->zip->getStream($entry['name']);
        if (!$input) {
            return false;
        }
        $output = fopen($target, 'wb');
        $size = $output ? @stream_copy_to_stream($input, $output, $entry['size']) : false;
        $isComplete = $size === $entry['size'] && (string) @fread($input, 1) === '';
        fclose($input);
        if ($output) {
            fclose($output);
        }
        // PHP remembers the size of a file from before it was written.
        clearstatcache(true, $target);
        return $isComplete && hexdec(hash_file('crc32b', $target)) === ($entry['crc'] & 0xFFFFFFFF);
    }

    public function close(): void
    {
        if ($this->zip) {
            $this->zip->close();
            $this->zip = null;
        }
    }

    private static function isSystemFile(string $name, array $folders): bool
    {
        return in_array('__MACOSX', $folders, true)
            // macOS keeps extra data about "a.png" in "._a.png".
            || strpos($name, '._') === 0
            || in_array(strtolower($name), self::SYSTEM_FILES, true);
    }
}
