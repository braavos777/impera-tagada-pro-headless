<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\UseCases;

use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\Support\ShopKey;
use ImperaTagadaProHeadless\Core\Support\View;

class AdminPageBuilder
{

    public function __construct(
        private readonly PluginConfig $config,
    ) {
        add_action('admin_menu', [$this, 'adminMenu']);
    }

    public function adminMenu(): void
    {
        add_menu_page(
            $this->config->adminMenuTitle,
            $this->config->adminMenuTitle,
            'manage_options',
            $this->config->slug,
            [$this, 'renderSettingsPage'],
            'dashicons-admin-generic'
        );
    }


    public function renderSettingsPage(): void
    {
        $this->renderMissingKeyNotice();

        View::render('admin-settings-page');
    }

    /**
     * Shown on this page only, not on every admin screen: a plugin that is
     * simply not configured yet is not a site-wide emergency.
     */
    private function renderMissingKeyNotice(): void
    {
        if (ShopKey::isConfigured()) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p><strong>%s</strong> no active proxy domain with a shop key: the card payment is not offered. Issue a key for this shop on each Tagada proxy ("Shop keys") and add the domain with its key id and secret below.</p></div>',
            esc_html($this->config->slug . ':')
        );
    }

}