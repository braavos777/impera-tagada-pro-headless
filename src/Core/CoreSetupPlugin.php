<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core;

use ImperaTagadaProHeadless\Core\Config\OptionKey;
use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Migration\Migration;

/**
 * The proxy domain pool lives in the plugin's own table (Migration). It
 * holds the shop keys, so a deactivation keeps it - only an uninstall drops it.
 */
class CoreSetupPlugin
{

    public function __construct(private readonly PluginConfig $config)
    {
    }

    public function activation(): void
    {
        Migration::maybeUpgrade();
    }

    public function deactivation(): void
    {
    }

    /**
     * Registered as a static callback, so it reads the config off ImperaMain:
     * WordPress loads the plugin entry file before running an uninstall hook,
     * and that is where the config is built.
     */
    public static function uninstall(): void
    {
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            return;
        }

        $config = ImperaMain::config();

        Migration::down($config);

        delete_option($config->option(OptionKey::RotateMode));
        delete_option($config->option(OptionKey::SharedKey));
    }

}
