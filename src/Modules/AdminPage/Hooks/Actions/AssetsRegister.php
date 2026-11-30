<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\Hooks\Actions;

use ImperaTagadaProHeadless\Core\Config\PluginConfig;

final class AssetsRegister
{

    /**
     * Version of the bundled assets/js/vendor/vue.min.js, used as the cache
     * buster for it.
     */
    private const VUE_VERSION = '2.7.16';

    public function __construct(private readonly PluginConfig $config)
    {
        //Admin assets
        add_action('admin_enqueue_scripts', [$this, 'register']);
    }

    public function register(string $hook ): void
    {

        if ($hook !== 'toplevel_page_' . $this->config->slug)
            return;


        wp_enqueue_style(
            $this->config->handle('admin-style'),
            $this->config->asset('css/admin-settings-page.css'),
            [],
            $this->config->version
        );

        /**
         * Vue ships with the plugin rather than coming off a CDN: an admin
         * screen has to work on a locked-down network, behind a strict CSP and
         * without handing a third party the referrer of every settings visit.
         */
        wp_enqueue_script(
            $this->config->handle('admin-vue'),
            $this->config->asset('js/vendor/vue.min.js'),
            [],
            self::VUE_VERSION,
            true
        );

        wp_enqueue_script(
            $this->config->handle('admin-js'),
            $this->config->asset('js/admin-settings-page.js'),
            ['jquery', $this->config->handle('admin-vue')],
            $this->config->version,
            true
        );


        $this->setLocalizeScript($this->config->handle('admin-js'));
    }

    private function setLocalizeScript(string $handle): void
    {

        wp_localize_script(
            $handle,
            'imperaWpApiSettings',
            [
                'baseApiUrl' => esc_url_raw(rest_url($this->config->restNamespace)),
                'nonce' => wp_create_nonce('wp_rest')
            ]
        );

    }

}