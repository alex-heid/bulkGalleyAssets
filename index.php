<?php

/**
 * @file plugins/generic/bulkGalleyAssets/index.php
 *
 * @brief OJS 3.3 starts the plugin here. OJS 3.5 does so only while installing it.
 */

// OJS 3.5 has no import().
if (!function_exists('import')) {
    return new \APP\plugins\generic\bulkGalleyAssets\BulkGalleyAssetsPlugin();
}

require_once __DIR__ . '/ojs33/BulkGalleyAssetsPlugin.inc.php';

return new BulkGalleyAssetsPlugin();
