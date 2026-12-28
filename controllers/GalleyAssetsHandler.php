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
use APP\handler\Handler;
use APP\plugins\generic\bulkGalleyAssets\classes\AssetsException;
use APP\plugins\generic\bulkGalleyAssets\classes\AssetsManager;
use APP\plugins\generic\bulkGalleyAssets\ojs35\Ojs35GalleyStore;
use PKP\core\JSONMessage;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;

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
        return $this->answer($request, fn (AssetsManager $manager) => $manager->checkFiles());
    }

    /**
     * Check one uploaded file, or the files in a ZIP, and keep what can be used as
     * temporary files. This doesn't change the galley.
     */
    public function uploadFile(array $args, Request $request): JSONMessage
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        return $this->answer($request, fn (AssetsManager $manager) => $manager->uploadFile('uploadedFile'));
    }

    /**
     * Attach one temporary file to the galley, or replace the attached file with the same name.
     */
    public function attachFile(array $args, Request $request): JSONMessage
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        return $this->answer($request, fn (AssetsManager $manager) => $manager->attachFile(
            (int) $request->getUserVar('temporaryFileId'),
            (int) $request->getUserVar('replaceFileId')
        ));
    }

    /**
     * Carry out an action on the galley and turn its result or error into an answer.
     */
    private function answer(Request $request, callable $action): JSONMessage
    {
        try {
            // If a file is replaced, the authorized submission file is that one, not the
            // galley file. authorize() has checked both.
            $store = Ojs35GalleyStore::create(
                (int) $request->getUserVar('submissionFileId'),
                $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION),
                $request->getUser()->getId()
            );
            if (!$store) {
                throw AssetsManager::error('notSupported');
            }
            return new JSONMessage(true, $action(new AssetsManager($store)) ?? '');
        } catch (AssetsException $exception) {
            return new JSONMessage(false, $exception->getMessage());
        }
    }
}
