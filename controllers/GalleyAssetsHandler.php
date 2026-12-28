<?php

/**
 * @file plugins/generic/bulkGalleyAssets/controllers/GalleyAssetsHandler.php
 *
 * @class GalleyAssetsHandler
 *
 * @brief Answers the requests of the "Add images and styles" window (OJS 3.5).
 */

namespace APP\plugins\generic\bulkGalleyAssets\controllers;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\plugins\generic\bulkGalleyAssets\classes\FileChecker;
use APP\plugins\generic\bulkGalleyAssets\classes\ReferenceChecker;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\JSONMessage;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFile;
use PKP\file\TemporaryFileManager;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;
use PKP\submission\Genre;
use PKP\submission\GenreDAO;
use PKP\submissionFile\SubmissionFile;

class GalleyAssetsHandler extends Handler
{
    public function __construct()
    {
        parent::__construct();
        // The same roles as in FileUploadWizardHandler. The policy below decides
        // whether a user may change this galley's file.
        $this->addRoleAssignment(
            [
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_AUTHOR,
                Role::ROLE_ID_REVIEWER,
                Role::ROLE_ID_ASSISTANT,
            ],
            ['checkFiles', 'uploadFile', 'attachFile']
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new SubmissionFileAccessPolicy(
            $request,
            $args,
            $roleAssignments,
            SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_MODIFY,
            (int) $request->getUserVar('submissionFileId')
        ));
        // OJS also requires permission for the file that is replaced. An author, for
        // example, may not replace a file that an editor uploaded.
        $replaceFileId = (int) $request->getUserVar('replaceFileId');
        if ($replaceFileId) {
            $this->addPolicy(new SubmissionFileAccessPolicy(
                $request,
                $args,
                $roleAssignments,
                SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_MODIFY,
                $replaceFileId
            ));
        }
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * List the files that the galley refers to but that are not attached to it.
     */
    public function checkFiles(array $args, Request $request): JSONMessage
    {
        $galleyFile = $this->getGalleyFile($request);
        if (!$galleyFile) {
            return $this->error('notSupported');
        }

        $names = [];
        $stylesheets = [];
        foreach ($this->getAttachedFiles($galleyFile) as $file) {
            // OJS uses this name when it connects references to files.
            $name = (string) $file->getLocalizedData('name');
            $names[] = $name;
            if ($file->getData('mimetype') === 'text/css' || preg_match('/\.css$/i', $name)) {
                $stylesheets[$name] = $this->read($file);
            }
        }

        $checker = new ReferenceChecker(
            $this->read($galleyFile),
            $galleyFile->getData('mimetype') === 'text/html'
        );
        $result = $checker->check($names, $stylesheets);

        $problems = [];
        foreach ($result['problems'] as $problem => $files) {
            $problems[] = [
                'message' => __("plugins.generic.bulkGalleyAssets.problem.{$problem}"),
                'files' => $files,
            ];
        }
        return new JSONMessage(true, [
            'attachedCount' => count($names),
            'isPublished' => $this->isPublished($galleyFile),
            'extensions' => FileChecker::extensions(),
            'maxFileSize' => $this->maxFileSize(),
            'missing' => $result['missing'],
            'problems' => $problems,
        ]);
    }

    /**
     * Check one uploaded file and keep it as a temporary file. This doesn't change the galley.
     */
    public function uploadFile(array $args, Request $request): JSONMessage
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        $galleyFile = $this->getGalleyFile($request);
        if (!$galleyFile) {
            return $this->error('notSupported');
        }

        $manager = new TemporaryFileManager();
        if (!$manager->uploadedFileExists('uploadedFile')) {
            $isTooLarge = in_array($_FILES['uploadedFile']['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            return $this->error($isTooLarge ? 'file.size' : 'file.failed');
        }
        // Check before OJS stores the file, because OJS shortens long names.
        $name = $_FILES['uploadedFile']['name'];
        $problem = FileChecker::check($_FILES['uploadedFile']['tmp_name'], $name);
        if ($problem) {
            return $this->error("file.{$problem}");
        }

        $attachedFiles = $this->getAttachedFiles($galleyFile, $name);
        if (count($attachedFiles) > 1) {
            return $this->error('file.ambiguous');
        }
        if (!$attachedFiles && !$this->getGenre($name, $request)) {
            return $this->error('file.genre');
        }

        $temporaryFile = $manager->handleUpload('uploadedFile', $request->getUser()->getId());
        if (!$temporaryFile) {
            return $this->error('file.failed');
        }
        return new JSONMessage(true, [
            'temporaryFileId' => $temporaryFile->getId(),
            // The attached file with the same name, if there is one.
            'replaceFileId' => $attachedFiles ? $attachedFiles[0]->getId() : null,
        ]);
    }

    /**
     * Attach one temporary file to the galley, or replace the attached file with the same name.
     */
    public function attachFile(array $args, Request $request): JSONMessage
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        $galleyFile = $this->getGalleyFile($request);
        if (!$galleyFile) {
            return $this->error('notSupported');
        }

        $userId = $request->getUser()->getId();
        $manager = new TemporaryFileManager();
        /** @var ?TemporaryFile $temporaryFile */
        $temporaryFile = $manager->getFile((int) $request->getUserVar('temporaryFileId'), $userId);
        if (!$temporaryFile || !is_file($temporaryFile->getFilePath())) {
            return $this->error('file.failed');
        }
        // Check again: other parts of OJS also create temporary files, without these checks.
        $name = $temporaryFile->getOriginalFileName();
        $problem = FileChecker::check($temporaryFile->getFilePath(), $name);
        if ($problem) {
            return $this->error("file.{$problem}");
        }

        // The galley may have changed since the user chose. Never replace a file without asking.
        $attachedFiles = $this->getAttachedFiles($galleyFile, $name);
        $attachedIds = array_map(fn (SubmissionFile $file) => $file->getId(), $attachedFiles);
        $replaceFileId = (int) $request->getUserVar('replaceFileId');
        if ($attachedIds !== ($replaceFileId ? [$replaceFileId] : [])) {
            return $this->error('file.changed');
        }
        $genre = $this->getGenre($name, $request);
        if (!$replaceFileId && !$genre) {
            return $this->error('file.genre');
        }

        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        $fileId = $this->store($temporaryFile, $submission);
        if ($replaceFileId) {
            Repo::submissionFile()->edit($attachedFiles[0], [
                'fileId' => $fileId,
                'uploaderUserId' => $userId,
            ]);
        } else {
            Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
                'submissionId' => $submission->getId(),
                'fileId' => $fileId,
                'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT,
                'genreId' => $genre->getId(),
                'name' => [$submission->getData('locale') => $name],
                'uploaderUserId' => $userId,
                'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE,
                'assocId' => $galleyFile->getId(),
            ]));
        }
        $manager->deleteById($temporaryFile->getId(), $userId);
        return new JSONMessage(true);
    }

    /**
     * The file of the galley, or null if it can't have dependent files.
     *
     * If a file is replaced, the authorized submission file is that one, not the
     * galley file. authorize() has checked both.
     */
    private function getGalleyFile(Request $request): ?SubmissionFile
    {
        $galleyFile = Repo::submissionFile()->get((int) $request->getUserVar('submissionFileId'));
        return $galleyFile->getData('fileStage') === SubmissionFile::SUBMISSION_FILE_PROOF
            && Repo::submissionFile()->supportsDependentFiles($galleyFile)
                ? $galleyFile
                : null;
    }

    /**
     * @param ?string $name Only files with exactly this name
     *
     * @return SubmissionFile[]
     */
    private function getAttachedFiles(SubmissionFile $galleyFile, ?string $name = null): array
    {
        return Repo::submissionFile()
            ->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$galleyFile->getId()])
            ->filterBySubmissionIds([$galleyFile->getData('submissionId')])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
            ->includeDependentFiles()
            ->getMany()
            ->filter(fn (SubmissionFile $file) => $name === null || $file->getLocalizedData('name') === $name)
            ->values()
            ->all();
    }

    private function isPublished(SubmissionFile $galleyFile): bool
    {
        $galley = Repo::galley()->get((int) $galleyFile->getData('assocId'));
        $publication = $galley ? Repo::publication()->get($galley->getData('publicationId')) : null;
        return $publication && $publication->getData('status') === Submission::STATUS_PUBLISHED;
    }

    /**
     * The journal's component for images or stylesheets. A journal can disable it.
     */
    private function getGenre(string $name, Request $request): ?Genre
    {
        /** @var GenreDAO $genreDao */
        $genreDao = DAORegistry::getDAO('GenreDAO');
        $key = FileChecker::extension($name) === 'css' ? 'STYLE' : 'IMAGE';
        $genre = $genreDao->getByKey($key, $request->getContext()->getId());
        return $genre && $genre->getEnabled() ? $genre : null;
    }

    /**
     * Copy a checked file into the folder of the submission.
     *
     * @return int The ID in the files table
     */
    private function store(TemporaryFile $temporaryFile, Submission $submission): int
    {
        $name = $temporaryFile->getOriginalFileName();
        $directory = Repo::submissionFile()->getSubmissionDir($submission->getData('contextId'), $submission->getId());
        $fileId = app()->get('file')->add(
            $temporaryFile->getFilePath(),
            $directory . '/' . uniqid() . '.' . FileChecker::extension($name)
        );
        // OJS guesses the type from the content and can take CSS or SVG for something
        // else. Browsers then refuse the file.
        DB::table('files')->where('file_id', $fileId)->update(['mimetype' => FileChecker::mimeType($name)]);
        return $fileId;
    }

    /**
     * The largest upload that PHP accepts, in bytes.
     */
    private function maxFileSize(): int
    {
        $limits = array_filter([
            ini_parse_quantity(ini_get('upload_max_filesize')),
            // Zero means no limit.
            ini_parse_quantity(ini_get('post_max_size')),
        ]);
        return $limits ? min($limits) : PHP_INT_MAX;
    }

    private function error(string $key): JSONMessage
    {
        return new JSONMessage(false, __("plugins.generic.bulkGalleyAssets.error.{$key}"));
    }

    private function read(SubmissionFile $file): string
    {
        return app()->get('file')->fs->read($file->getData('path'));
    }
}
