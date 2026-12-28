<?php

/**
 * @file plugins/generic/bulkGalleyAssets/ojs33/BulkGalleyAssetsPlugin.inc.php
 *
 * @class BulkGalleyAssetsPlugin
 *
 * @brief Attach many images and stylesheets at once to an HTML or XML galley (OJS 3.3).
 *
 * The code in this folder must run on PHP 7.3.
 */

import('lib.pkp.classes.plugins.GenericPlugin');

class BulkGalleyAssetsPlugin extends GenericPlugin
{
    /** The component that answers the requests of the window */
    private const HANDLER = 'plugins.generic.bulkGalleyAssets.ojs33.GalleyAssetsHandler';

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }
        if ($this->getEnabled($mainContextId)) {
            HookRegistry::register('TemplateManager::display', [$this, 'addEditorScripts']);
            HookRegistry::register('TemplateManager::fetch', [$this, 'addRowAction']);
            HookRegistry::register('LoadComponentHandler', [$this, 'loadHandler']);
        }
        return true;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.bulkGalleyAssets.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.bulkGalleyAssets.description');
    }

    /**
     * Use the same locale files as OJS 3.5: "es" for es_ES, and "en" if there is no translation.
     *
     * @copydoc Plugin::getLocaleFilename()
     */
    public function getLocaleFilename($locale)
    {
        foreach ([$locale, substr($locale, 0, 2), 'en'] as $folder) {
            $path = "{$this->getPluginPath()}/locale/{$folder}/locale.po";
            if (file_exists($path)) {
                return [$path];
            }
        }
        return [];
    }

    /**
     * Load the scripts of the window. They only run on editorial pages.
     */
    public function addEditorScripts($hookName, $args)
    {
        $templateManager = $args[0];
        $baseUrl = Application::get()->getRequest()->getBaseUrl();
        foreach (['assetsWindow', 'openWindow33'] as $name) {
            $script = "{$this->getPluginPath()}/js/{$name}.js";
            $templateManager->addJavaScript(
                "bulkGalleyAssets-{$name}",
                // The file time makes browsers load the new script after an update.
                "{$baseUrl}/{$script}?v=" . filemtime($script),
                ['priority' => STYLE_SEQUENCE_LAST, 'contexts' => 'backend']
            );
        }
        return false;
    }

    /**
     * Add "Add images and styles" below a galley, next to Edit and Delete.
     *
     * The galley list has no hook for this. But OJS assigns the row to the template
     * just before it calls this hook, and the template then shows the row's actions.
     */
    public function addRowAction($hookName, $args)
    {
        [$templateManager, $template] = $args;
        if ($template !== 'controllers/grid/gridRow.tpl') {
            return false;
        }
        $row = $templateManager->getTemplateVars('row');
        // OJS makes the list read-only for authors and once the article is published. This is
        // for display only: the server must check permissions on every request.
        if (!is_a($row, 'ArticleGalleyGridRow') || !$row->_isEditable || !is_a($row->getData(), 'ArticleGalley')) {
            return false;
        }
        $file = $row->getData()->getFile();
        if (!$file || !Services::get('submissionFile')->supportsDependentFiles($file)) {
            return false;
        }

        import('lib.pkp.classes.linkAction.LinkAction');
        import('lib.pkp.classes.linkAction.request.AjaxModal');
        $request = Application::get()->getRequest();
        $title = __('plugins.generic.bulkGalleyAssets.menuItem');
        // The window's Vue instance. OJS removes it when the window closes.
        $windowId = 'bulkGalleyAssets-' . $file->getId();
        $url = $request->getDispatcher()->url($request, ROUTE_COMPONENT, null, self::HANDLER, 'openWindow', null, [
            'submissionId' => $file->getData('submissionId'),
            'submissionFileId' => $file->getId(),
            'stageId' => WORKFLOW_STAGE_ID_PRODUCTION,
        ]);
        $row->addAction(new LinkAction(
            'bulkGalleyAssets',
            new AjaxModal($url, $title, 'modal_add_file', true, null, [$windowId]),
            $title,
            'add'
        ));
        return false;
    }

    /**
     * Let OJS use the handler in this folder.
     */
    public function loadHandler($hookName, $args)
    {
        return $args[0] === self::HANDLER;
    }
}
