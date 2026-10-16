<?php
/**
 * Deleting the plugin.
 *
 * WordPress requires a plugin to be deactivated before it can be deleted, so the
 * deactivation hook has already told the service this shop is away. This runs only to
 * sharpen the reason that gets recorded — and to say it once more if the earlier call
 * never got through, which costs one request and changes nothing when it did.
 *
 * Only local diagnostic events and their consent/delivery settings are removed.
 * Deleting the plugin preserves the shop's translations and remote data.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// The loader is tradegear.php in the WordPress.org package and sd-translate.php in the
// compatibility upgrade; deleting either must not fatal on a missing file.
foreach (['tradegear.php', 'sd-translate.php'] as $tradegear_loader) {
    if (file_exists(__DIR__ . '/' . $tradegear_loader)) {
        require_once __DIR__ . '/' . $tradegear_loader;
        break;
    }
}
if (!class_exists('TradeGear_Lifecycle')) {
    return;
}

TradeGear_Lifecycle::uninstalled();
TradeGear_Diagnostics::unschedule();
TradeGear_Diagnostics::clear();
delete_option(TradeGear_Diagnostics::CONSENT);
delete_option(TradeGear_Diagnostics::LOCK);
