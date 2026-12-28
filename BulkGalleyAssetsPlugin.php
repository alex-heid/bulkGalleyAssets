<?php

/**
 * @file plugins/generic/bulkGalleyAssets/BulkGalleyAssetsPlugin.php
 *
 * @class BulkGalleyAssetsPlugin
 *
 * @brief Attach many images and stylesheets at once to an HTML or XML galley (OJS 3.5).
 *
 * OJS 3.3 starts with index.php instead.
 */

namespace APP\plugins\generic\bulkGalleyAssets;

use APP\core\Application;
use APP\plugins\generic\bulkGalleyAssets\controllers\GalleyAssetsHandler;
use APP\template\TemplateManager;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;

class BulkGalleyAssetsPlugin extends GenericPlugin
{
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
            Hook::add('TemplateManager::display', $this->addEditorScripts(...));
            Hook::add('LoadComponentHandler', $this->loadHandler(...));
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
     * Load the scripts that add the menu item and its window. They only run on editorial pages.
     */
    public function addEditorScripts(string $hookName, array $args): bool
    {
        /** @var TemplateManager $templateManager */
        $templateManager = $args[0];
        $baseUrl = Application::get()->getRequest()->getBaseUrl();
        foreach (['assetsWindow', 'galleyMenu'] as $name) {
            $script = $this->getPluginPath() . "/js/{$name}.js";
            $templateManager->addJavaScript(
                "bulkGalleyAssets-{$name}",
                // The file time makes browsers load the new script after an update.
                "{$baseUrl}/{$script}?v=" . filemtime($script),
                [
                    // After OJS's own script, which defines pkp.registry.
                    'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
                    'contexts' => 'backend',
                ]
            );
        }
        return Hook::CONTINUE;
    }

    /**
     * Let OJS find the handler that answers the script's requests.
     */
    public function loadHandler(string $hookName, array $args): bool
    {
        if ($args[0] !== 'plugins.generic.bulkGalleyAssets.controllers.GalleyAssetsHandler') {
            return Hook::CONTINUE;
        }
        $args[2] = new GalleyAssetsHandler();
        return Hook::ABORT;
    }
}
