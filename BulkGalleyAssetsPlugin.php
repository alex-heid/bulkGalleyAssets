<?php

/**
 * @file plugins/generic/bulkGalleyAssets/BulkGalleyAssetsPlugin.php
 *
 * @class BulkGalleyAssetsPlugin
 *
 * @brief Attach many images and stylesheets at once to an HTML or XML galley.
 */

namespace APP\plugins\generic\bulkGalleyAssets;

use APP\core\Application;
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
            Hook::add('TemplateManager::display', $this->addEditorScript(...));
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
     * Load the script that adds the menu item. It only runs on editorial pages.
     */
    public function addEditorScript(string $hookName, array $args): bool
    {
        /** @var TemplateManager $templateManager */
        $templateManager = $args[0];
        $script = $this->getPluginPath() . '/js/galleyMenu.js';
        $templateManager->addJavaScript(
            'bulkGalleyAssets',
            // The file time makes browsers load the new script after an update.
            Application::get()->getRequest()->getBaseUrl() . "/{$script}?v=" . filemtime($script),
            [
                // After OJS's own script, which defines pkp.registry.
                'priority' => TemplateManager::STYLE_SEQUENCE_LAST,
                'contexts' => 'backend',
            ]
        );
        return Hook::CONTINUE;
    }
}
