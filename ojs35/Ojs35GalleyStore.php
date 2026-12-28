<?php

/**
 * @file plugins/generic/bulkGalleyAssets/ojs35/Ojs35GalleyStore.php
 *
 * @class Ojs35GalleyStore
 *
 * @brief A galley and its attached files in OJS 3.5.
 */

namespace APP\plugins\generic\bulkGalleyAssets\ojs35;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\bulkGalleyAssets\classes\FileChecker;
use APP\plugins\generic\bulkGalleyAssets\classes\GalleyStore;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFileDAO;
use PKP\file\TemporaryFileManager;
use PKP\submission\Genre;
use PKP\submission\GenreDAO;
use PKP\submissionFile\SubmissionFile;

class Ojs35GalleyStore implements GalleyStore
{
    private function __construct(
        private SubmissionFile $galleyFile,
        private Submission $submission,
        private int $userId
    ) {
    }

    /**
     * @return ?self Null if the file is not a galley file that can have attached files
     */
    public static function create(int $submissionFileId, Submission $submission, int $userId): ?self
    {
        $galleyFile = Repo::submissionFile()->get($submissionFileId, $submission->getId());
        return $galleyFile
            && $galleyFile->getData('fileStage') === SubmissionFile::SUBMISSION_FILE_PROOF
            && Repo::submissionFile()->supportsDependentFiles($galleyFile)
                ? new self($galleyFile, $submission, $userId)
                : null;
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
        $galley = Repo::galley()->get((int) $this->galleyFile->getData('assocId'));
        $publication = $galley ? Repo::publication()->get($galley->getData('publicationId')) : null;
        return $publication && $publication->getData('status') === Submission::STATUS_PUBLISHED
            ? __('plugins.generic.bulkGalleyAssets.publishedWarning')
            : null;
    }

    public function connectsCssUrls(): bool
    {
        return true;
    }

    public function getAttachedFiles(): array
    {
        return Repo::submissionFile()
            ->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$this->galleyFile->getId()])
            ->filterBySubmissionIds([$this->submission->getId()])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
            ->includeDependentFiles()
            ->getMany()
            ->map(fn (SubmissionFile $file) => [
                'id' => $file->getId(),
                // OJS uses this name when it connects references to files.
                'name' => (string) $file->getLocalizedData('name'),
                'mimeType' => $file->getData('mimetype'),
            ])
            ->values()
            ->all();
    }

    public function readAttachedFile(int $id): string
    {
        return $this->read(Repo::submissionFile()->get($id));
    }

    public function hasGenre(string $genreKey): bool
    {
        return $this->getGenre($genreKey) !== null;
    }

    public function keepUpload(string $field): ?int
    {
        $temporaryFile = (new TemporaryFileManager())->handleUpload($field, $this->userId);
        return $temporaryFile ? $temporaryFile->getId() : null;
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
        return $temporaryFileDao->insertObject($temporaryFile);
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
        Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
            'submissionId' => $this->submission->getId(),
            'fileId' => $this->store($path, $name, $mimeType),
            'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT,
            'genreId' => $this->getGenre($genreKey)->getId(),
            'name' => [$this->submission->getData('locale') => $name],
            'uploaderUserId' => $this->userId,
            'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE,
            'assocId' => $this->galleyFile->getId(),
        ]));
    }

    public function replace(int $id, string $path, string $name, string $mimeType): void
    {
        Repo::submissionFile()->edit(Repo::submissionFile()->get($id), [
            'fileId' => $this->store($path, $name, $mimeType),
            'uploaderUserId' => $this->userId,
        ]);
    }

    /**
     * Copy a file into the folder of the submission.
     *
     * @return int The ID in the files table
     */
    private function store(string $path, string $name, string $mimeType): int
    {
        $directory = Repo::submissionFile()->getSubmissionDir($this->submission->getData('contextId'), $this->submission->getId());
        $fileId = app()->get('file')->add(
            $path,
            $directory . '/' . uniqid() . '.' . FileChecker::extension($name)
        );
        DB::table('files')->where('file_id', $fileId)->update(['mimetype' => $mimeType]);
        return $fileId;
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
        return app()->get('file')->fs->read($file->getData('path'));
    }
}
