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
use APP\plugins\generic\bulkGalleyAssets\classes\ReferenceChecker;
use PKP\core\JSONMessage;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;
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
            ['checkFiles']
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
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * List the files that the galley refers to but that are not attached to it.
     */
    public function checkFiles(array $args, Request $request): JSONMessage
    {
        /** @var SubmissionFile $galleyFile */
        $galleyFile = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION_FILE);
        if (
            $galleyFile->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_PROOF
            || !Repo::submissionFile()->supportsDependentFiles($galleyFile)
        ) {
            return new JSONMessage(false, __('plugins.generic.bulkGalleyAssets.error.notSupported'));
        }

        $attachedFiles = Repo::submissionFile()
            ->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$galleyFile->getId()])
            ->filterBySubmissionIds([$galleyFile->getData('submissionId')])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
            ->includeDependentFiles()
            ->getMany();

        $names = [];
        $stylesheets = [];
        foreach ($attachedFiles as $file) {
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
            'missing' => $result['missing'],
            'problems' => $problems,
        ]);
    }

    private function read(SubmissionFile $file): string
    {
        return app()->get('file')->fs->read($file->getData('path'));
    }
}
