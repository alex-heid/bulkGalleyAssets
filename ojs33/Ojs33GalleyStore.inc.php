<?php

/**
 * @file plugins/generic/bulkGalleyAssets/ojs33/Ojs33GalleyStore.inc.php
 *
 * @class Ojs33GalleyStore
 *
 * @brief A galley and its attached files in OJS 3.3.
 */

use APP\plugins\generic\bulkGalleyAssets\classes\FileChecker;
use APP\plugins\generic\bulkGalleyAssets\classes\GalleyStore;
use Illuminate\Database\Capsule\Manager as Capsule;

import('lib.pkp.classes.file.TemporaryFileManager');
import('lib.pkp.classes.submission.SubmissionFile');

class Ojs33GalleyStore implements GalleyStore
{
    /** @var SubmissionFile */
    private $galleyFile;

    /** @var Submission */
    private $submission;

    /** @var PKPRequest */
    private $request;

    /** @var int */
    private $userId;

    /** @var ArticleGalley[] The galleys that use the file, in each version of the article */
    private $galleys = [];

    /** @var bool Whether one of them is in a version that is not published */
    private $isEditable = false;

    /** @var bool Whether one of them is in a published version */
    private $isPublished = false;

    private function __construct(SubmissionFile $galleyFile, Submission $submission, PKPRequest $request)
    {
        $this->galleyFile = $galleyFile;
        $this->submission = $submission;
        $this->request = $request;
        $this->userId = (int) $request->getUser()->getId();

        // In 3.3.0-10 to -22, all versions of an article share their galley files.
        foreach ((array) $submission->getData('publications') as $publication) {
            foreach ((array) $publication->getData('galleys') as $galley) {
                if ((int) $galley->getData('submissionFileId') !== (int) $galleyFile->getId()) {
                    continue;
                }
                $this->galleys[] = $galley;
                if ((int) $publication->getData('status') === STATUS_PUBLISHED) {
                    $this->isPublished = true;
                } else {
                    $this->isEditable = true;
                }
            }
        }
    }

    /**
     * @return ?self Null if the file is not a galley file that can have attached files
     */
    public static function create(int $submissionFileId, Submission $submission, PKPRequest $request): ?self
    {
        $galleyFile = Services::get('submissionFile')->get($submissionFileId);
        return $galleyFile
            && (int) $galleyFile->getData('submissionId') === (int) $submission->getId()
            && (int) $galleyFile->getData('fileStage') === SUBMISSION_FILE_PROOF
            && Services::get('submissionFile')->supportsDependentFiles($galleyFile)
                ? new self($galleyFile, $submission, $request)
                : null;
    }

    /**
     * Whether OJS lets editors change the galley. OJS 3.3 doesn't once it is published.
     */
    public function isEditable(): bool
    {
        return $this->isEditable;
    }

    public function getGalleyLabel(): string
    {
        return $this->galleys ? (string) end($this->galleys)->getLabel() : '';
    }

    public function isHtml(): bool
    {
        return $this->galleyFile->getData('mimetype') === 'text/html';
    }

    public function readGalley(): string
    {
        return $this->read($this->galleyFile);
    }

    public function getWarning(): ?string
    {
        return $this->isPublished ? __('plugins.generic.bulkGalleyAssets.sharedWarning') : null;
    }

    public function connectsCssUrls(): bool
    {
        // HtmlArticleGalleyPlugin does this since 3.3.0-11.
        return Application::get()->getCurrentVersion()->compare('3.3.0.11') >= 0;
    }

    public function getAttachedFiles(): array
    {
        $files = [];
        $submissionFiles = Services::get('submissionFile')->getMany([
            'assocTypes' => [ASSOC_TYPE_SUBMISSION_FILE],
            'assocIds' => [$this->galleyFile->getId()],
            'submissionIds' => [$this->submission->getId()],
            'fileStages' => [SUBMISSION_FILE_DEPENDENT],
            'includeDependentFiles' => true,
        ]);
        foreach ($submissionFiles as $file) {
            $files[] = [
                'id' => (int) $file->getId(),
                // OJS uses this name when it connects references to files.
                'name' => (string) $file->getLocalizedData('name'),
                'mimeType' => $file->getData('mimetype'),
            ];
        }
        return $files;
    }

    public function readAttachedFile(int $id): string
    {
        return $this->read(Services::get('submissionFile')->get($id));
    }

    public function hasGenre(string $genreKey): bool
    {
        return $this->getGenre($genreKey) !== null;
    }

    public function keepUpload(string $field): ?int
    {
        $temporaryFile = (new TemporaryFileManager())->handleUpload($field, $this->userId);
        return $temporaryFile ? (int) $temporaryFile->getId() : null;
    }

    public function createTemporaryPath(): ?string
    {
        // The same steps as TemporaryFileManager::handleUpload(), which only takes uploads.
        $manager = new TemporaryFileManager();
        $directory = $manager->getBasePath();
        if (!$manager->fileExists($directory, 'dir')) {
            $manager->mkdirtree($directory);
        }
        return tempnam($directory, 'zip') ?: null;
    }

    public function keepTemporaryPath(string $path, string $name, string $mimeType): int
    {
        /** @var TemporaryFileDAO $temporaryFileDao */
        $temporaryFileDao = DAORegistry::getDAO('TemporaryFileDAO');
        $temporaryFile = $temporaryFileDao->newDataObject();
        $temporaryFile->setUserId($this->userId);
        $temporaryFile->setServerFileName(basename($path));
        $temporaryFile->setFileType($mimeType);
        $temporaryFile->setFileSize(filesize($path));
        $temporaryFile->setOriginalFileName($name);
        $temporaryFile->setDateUploaded(Core::getCurrentDate());
        return (int) $temporaryFileDao->insertObject($temporaryFile);
    }

    public function getTemporaryFile(int $id): ?array
    {
        $temporaryFile = (new TemporaryFileManager())->getFile($id, $this->userId);
        return $temporaryFile
            ? ['path' => $temporaryFile->getFilePath(), 'name' => $temporaryFile->getOriginalFileName()]
            : null;
    }

    public function deleteTemporaryFile(int $id): void
    {
        (new TemporaryFileManager())->deleteById($id, $this->userId);
    }

    public function attach(string $path, string $name, string $mimeType, string $genreKey): void
    {
        $file = DAORegistry::getDAO('SubmissionFileDAO')->newDataObject();
        $file->setAllData([
            'submissionId' => $this->submission->getId(),
            'fileId' => $this->store($path, $name, $mimeType),
            'fileStage' => SUBMISSION_FILE_DEPENDENT,
            'genreId' => $this->getGenre($genreKey)->getId(),
            'name' => [$this->submission->getData('locale') => $name],
            'uploaderUserId' => $this->userId,
            'assocType' => ASSOC_TYPE_SUBMISSION_FILE,
            'assocId' => $this->galleyFile->getId(),
        ]);
        Services::get('submissionFile')->add($file, $this->request);
    }

    public function replace(int $id, string $path, string $name, string $mimeType): void
    {
        $service = Services::get('submissionFile');
        $service->edit($service->get($id), [
            'fileId' => $this->store($path, $name, $mimeType),
            'uploaderUserId' => $this->userId,
        ], $this->request);
    }

    /**
     * Copy a file into the folder of the submission.
     *
     * @return int The ID in the files table
     */
    private function store(string $path, string $name, string $mimeType): int
    {
        $directory = Services::get('submissionFile')->getSubmissionDir(
            $this->submission->getData('contextId'),
            $this->submission->getId()
        );
        $fileId = Services::get('file')->add(
            $path,
            $directory . '/' . uniqid() . '.' . FileChecker::extension($name)
        );
        Capsule::table('files')->where('file_id', '=', $fileId)->update(['mimetype' => $mimeType]);
        return (int) $fileId;
    }

    /**
     * The journal's component for images or stylesheets. A journal can disable it.
     */
    private function getGenre(string $genreKey): ?Genre
    {
        /** @var GenreDAO $genreDao */
        $genreDao = DAORegistry::getDAO('GenreDAO');
        $genre = $genreDao->getByKey($genreKey, $this->submission->getData('contextId'));
        return $genre && $genre->getEnabled() ? $genre : null;
    }

    private function read(SubmissionFile $file): string
    {
        return Services::get('file')->fs->read($file->getData('path'));
    }
}
