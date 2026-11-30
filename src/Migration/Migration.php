<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Migration;

use ImperaTagadaProHeadless\Core\Config\OptionKey;
use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\ShopConnect\SecretBox;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;

/**
 * The proxy domain pool: one row per proxy domain, each with the shop key
 * (key id + encrypted secret) issued for this shop on THAT proxy.
 *
 * 1.0.0 also moves the single proxy domain and shop key of the old gateway
 * settings (or wp-config constants) into the pool as its first row, and
 * drops them from the settings - there is no fallback to them any more.
 */
final class Migration
{

    public const DB_VERSION = '1.0.0';

    /** Old gateway settings, gone since the pool. */
    private const LEGACY_FIELDS = ['proxy_domain', 'shop_key_id', 'shop_key_secret'];

    /**
     * Runs on every request (plugins_loaded), but does real work
     * only when DB_VERSION differs from the stored one.
     */
    public static function maybeUpgrade(): void
    {
        $config = ImperaMain::config();

        $dbOptionKey = $config->option(OptionKey::DbVersion);

        if (get_option($dbOptionKey) === self::DB_VERSION) {
            return;
        }

        self::up($config);
        self::importLegacySettings($config);

        add_option($config->option(OptionKey::RotateMode), RotateMode::TIME->value);
        update_option($dbOptionKey, self::DB_VERSION);
    }

    public static function up(PluginConfig $config): void
    {
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $domain_proxy_table = $config->table($wpdb);

        $sql = "CREATE TABLE $domain_proxy_table (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `domain` VARCHAR(255) NOT NULL,
                    `key_id` VARCHAR(32) NOT NULL DEFAULT '',
                    `secret_enc` TEXT DEFAULT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `blocked_at` TIMESTAMP NULL DEFAULT NULL,
                    `block_reason` TEXT DEFAULT NULL,
                    `payment_limit` INT UNSIGNED NOT NULL DEFAULT 10,
                    `payment_count` INT UNSIGNED NOT NULL DEFAULT 0,
                    `amount_limit` DECIMAL(12,2) NOT NULL DEFAULT 5000,
                    `amount_paid` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `time_limit` INT UNSIGNED NOT NULL DEFAULT 180,
                    `expires_at` TIMESTAMP NULL DEFAULT NULL,
                    `last_used_at` TIMESTAMP NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY  (`id`),
                    UNIQUE KEY `domain_unique` (`domain`),
                    KEY `idx_is_active` (`is_active`),
                    KEY `idx_key_id` (`key_id`)
                ) {$charset_collate} ENGINE = InnoDB;";

        dbDelta($sql);

    }

    /**
     * The one proxy domain and key of the settings become the pool's first
     * row (a wp-config key wins over the settings, as it used to), then the
     * old fields are removed from the settings row.
     */
    public static function importLegacySettings(PluginConfig $config): void
    {
        global $wpdb;

        $option   = 'woocommerce_' . $config->gatewayId . '_settings';
        $settings = get_option($option, []);
        $settings = is_array($settings) ? $settings : [];

        $domain = strtolower(trim((string) ($settings['proxy_domain'] ?? '')));
        $domain = explode('/', (string) preg_replace('#^https?://#', '', $domain), 2)[0];
        $keyId  = self::legacyValue($config, 'key_id', $settings['shop_key_id'] ?? '');
        $secret = self::legacyValue($config, 'secret', $settings['shop_key_secret'] ?? '');
        $table  = $config->table($wpdb);

        $complete = $domain !== '' && preg_match('/^mk_[a-f0-9]{16}$/', $keyId) === 1 && strlen($secret) >= 32;

        // A half-filled old configuration is left where it is: it is not
        // usable in the pool, and dropping it would lose what the admin typed.
        if (!$complete && ($domain !== '' || $keyId !== '' || $secret !== '')) {
            ImperaMain::logger()->warn('Migration: the old proxy domain / shop key settings are incomplete and were not moved into the domain pool.');

            return;
        }

        if ($complete) {
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE domain = %s LIMIT 1", $domain));

            if ($exists === null) {
                $wpdb->insert($table, [
                    'domain'       => $domain,
                    'key_id'       => $keyId,
                    'secret_enc'   => SecretBox::encrypt($secret, Domain::SECRET_INFO),
                    'is_active'    => 1,
                    'last_used_at' => Utils::nowTime()->format('Y-m-d H:i:s'),
                ]);
            }
        }

        $changed = false;

        foreach (self::LEGACY_FIELDS as $field) {
            if (array_key_exists($field, $settings)) {
                unset($settings[$field]);
                $changed = true;
            }
        }

        if ($changed) {
            update_option($option, $settings);
        }
    }

    private static function legacyValue(PluginConfig $config, string $suffix, mixed $fromSettings): string
    {
        $constant = $config->constantName($suffix);

        if (defined($constant) && trim((string) constant($constant)) !== '') {
            return trim((string) constant($constant));
        }

        return trim(is_scalar($fromSettings) ? (string) $fromSettings : '');
    }

    public static function down(PluginConfig $config): void
    {
        global $wpdb;

        $table = $config->table($wpdb);

        $wpdb->query("DROP TABLE IF EXISTS {$table}");

        delete_option($config->option(OptionKey::DbVersion));
    }

}
