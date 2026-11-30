<?php


declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy;


use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;

class AmountLimitRotationStrategy implements RotationStrategyInterface
{
    public function getType(): RotateMode
    {
        return RotateMode::AMOUNT_LIMIT;
    }

    public function shouldRotate(Domain $domain): bool
    {
        return $domain->getAmountPaid() >= $domain->getAmountLimit();
    }

    public function applyUsage(Domain $domain, float $amount = 0.00): void
    {
        $domain->addPaidAmount($amount);
    }

    public function onRotate(Domain $domain): void
    {
        $domain->resetAmountPaid();
    }
}
