<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy;

use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;

final class RotationStrategyFactory
{
    /**
     * Resolves a concrete strategy instance based on the provided Enum mode.
     */
    public static function create(RotateMode $mode): RotationStrategyInterface
    {
        return match ($mode) {
            RotateMode::TIME          => new TimeRotationStrategy(),
            RotateMode::PAYMENT_LIMIT => new PaymentLimitRotationStrategy(),
            RotateMode::AMOUNT_LIMIT  => new AmountLimitRotationStrategy(),
        };
    }
}
