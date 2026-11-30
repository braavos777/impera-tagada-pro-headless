<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\Enums;

/**
 * Enum RotateMode
 *
 * Defines the strategy types for rotating proxy.
 */
enum RotateMode: string
{
    case TIME = 'time';                   // Rotation based on time intervals
    case PAYMENT_LIMIT = 'payment_limit'; // Rotation based on the total number of processed payments
    case AMOUNT_LIMIT = 'amount_limit';   // Rotation based on the cumulative financial volume (amount)

    /**
     * Returns a human-readable label for each rotation mode.
     * Useful for displaying in the WordPress admin panel or logs.
     *
     * @return string The translated or descriptive label.
     */
    public function label(): string
    {
        return match($this) {
            self::TIME          => '⏱ Time Rotation',
            self::PAYMENT_LIMIT => '💳 Payment Count',
            self::AMOUNT_LIMIT  => '💰 Payment Amount',
        };
    }

    /**
     * Converts the enum cases into an associative array.
     * This structure is natively compatible with WooCommerce form field options (select dropdowns).
     *
     * @return array<string, string> Array where the key is the raw value and the value is the label.
     */
    public static function asOptionsArray(): array
    {
        $options = [];

        foreach (self::cases() as $mode) {
            $options[$mode->value] = $mode->label();
        }

        return $options;
    }
}
