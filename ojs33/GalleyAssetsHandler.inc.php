<?php

/**
 * @file plugins/generic/bulkGalleyAssets/ojs33/GalleyAssetsHandler.inc.php
 *
 * @class GalleyAssetsHandler
 *
 * @brief Answers the requests of the "Add images and styles" window (OJS 3.3).
 */

use APP\plugins\generic\bulkGalleyAssets\classes\AssetsException;
use APP\plugins\generic\bulkGalleyAssets\classes\AssetsManager;

import('classes.handler.Handler');
import('lib.pkp.classes.core.JSONMessage');

foreach (['AssetsException', 'AssetsManager', 'FileChecker', 'GalleyStore', 'ReferenceChecker', 'ZipReader'] as $class) {
    require_once __DIR__ . "/../classes/{$class}.php";
}
require_once __DIR__ . '/Ojs33GalleyStore.inc.php';

class GalleyAssetsHandler extends Handler
{
    public function __construct()
    {
        parent::__construct();
        // The same roles as in FileUploadWizardHandler. The policy below decides
        // whether a user may change this galley's file.
        $this->addRoleAssignment(
            [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_AUTHOR, ROLE_ID_REVIEWER, ROLE_ID_ASSISTANT],
            ['openWindow', 'checkFiles', 'uploadFile', 'attachFile']
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        import('lib.pkp.classes.security.authorization.SubmissionFileAccessPolicy');
        $this->addPolicy(new SubmissionFileAccessPolicy(
            $request,
            $args,
            $roleAssignments,
            SUBMISSION_FILE_ACCESS_MODIFY,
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
                SUBMISSION_FILE_ACCESS_MODIFY,
                $replaceFileId
            ));
        }
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * The content of the window: an empty element that js/openWindow33.js fills.
     */
    public function openWindow($args, $request)
    {
        return $this->answer($request, function (AssetsManager $manager, Ojs33GalleyStore $store) use ($request) {
            $urls = [];
            foreach (['checkFiles', 'uploadFile', 'attachFile'] as $op) {
                $urls[$op] = $request->getRouter()->url($request, null, null, $op, null, [
                    'submissionId' => (int) $request->getUserVar('submissionId'),
                    'submissionFileId' => (int) $request->getUserVar('submissionFileId'),
                    'stageId' => (int) $request->getUserVar('stageId'),
                ]);
            }
            $texts = [];
            foreach (json_decode(file_get_contents(__DIR__ . '/../registry/uiLocaleKeysBackend.json')) as $key) {
                $texts[$key] = __($key);
            }
            $id = 'bulkGalleyAssets-' . (int) $request->getUserVar('submissionFileId');
            $options = json_encode([
                'id' => $id,
                'texts' => $texts,
                'props' => [
                    'galleyName' => $store->getGalleyLabel(),
                    'urls' => $urls,
                    'initialState' => $manager->checkFiles(),
                ],
                // File names must not be able to end the script element.
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            // OJS asks the first form in a window whether the window may close.
            return "<form id=\"{$id}-form\" hidden></form><div id=\"{$id}\"></div>"
                . "<script>window.bulkGalleyAssets.open({$options});</script>";
        });
    }

    /**
     * List the files that the galley refers to but that are not attached to it.
     */
    public function checkFiles($args, $request)
    {
        return $this->answer($request, function (AssetsManager $manager) {
            return $manager->checkFiles();
        });
    }

    /**
     * Check one uploaded file, or the files in a ZIP, and keep what can be used as
     * temporary files. This doesn't change the galley.
     */
    public function uploadFile($args, $request)
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        return $this->answer($request, function (AssetsManager $manager) {
            return $manager->uploadFile('uploadedFile');
        });
    }

    /**
     * Attach one temporary file to the galley, or replace the attached file with the same name.
     */
    public function attachFile($args, $request)
    {
        if (!$request->checkCSRF()) {
            return new JSONMessage(false, __('form.csrfInvalid'));
        }
        return $this->answer($request, function (AssetsManager $manager) use ($request) {
            $manager->attachFile(
                (int) $request->getUserVar('temporaryFileId'),
                (int) $request->getUserVar('replaceFileId')
            );
        });
    }

    /**
     * Carry out an action on the galley and turn its result or error into an answer.
     */
    private function answer($request, callable $action): JSONMessage
    {
        try {
            // If a file is replaced, the authorized submission file is that one, not the
            // galley file. authorize() has checked both.
            $store = Ojs33GalleyStore::create(
                (int) $request->getUserVar('submissionFileId'),
                $this->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION),
                $request
            );
            if (!$store) {
                throw AssetsManager::error('notSupported');
            }
            // The upload wizard has the same rule for galley files, see RepresentationUploadAccessPolicy.
            if (!$store->isEditable()) {
                throw AssetsManager::error('published');
            }
            return new JSONMessage(true, $action(new AssetsManager($store), $store) ?? '');
        } catch (AssetsException $exception) {
            return new JSONMessage(false, $exception->getMessage());
        }
    }
}
