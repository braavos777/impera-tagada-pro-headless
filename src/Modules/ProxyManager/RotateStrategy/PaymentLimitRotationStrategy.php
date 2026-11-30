<?php


declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy;


use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;


class PaymentLimitRotationStrategy implements RotationStrategyInterface
{
    public function getType(): RotateMode
    {
        return RotateMode::PAYMENT_LIMIT;
    }

    public function shouldRotate(Domain $domain): bool
    {
        return $domain->getPaymentCount() >= $domain->getPaymentLimit();
    }

    public function applyUsage(Domain $domain, float $amount = 0.00): void
    {
        $domain->incrementPaymentCount();
    }

    public function onRotate(Domain $domain): void
    {
        $domain->resetPaymentCount();
    }

}
