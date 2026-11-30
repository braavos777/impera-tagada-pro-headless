<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy;

use DateTimeImmutable;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;

interface RotationStrategyInterface
{
    public function getType(): RotateMode;

    public function shouldRotate(Domain $domain): bool;

    public function applyUsage(Domain $domain, float $amount = 0.00): void;

    public function onRotate(Domain $domain): void;
}
