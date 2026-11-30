<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy;


use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;

final class TimeRotationStrategy implements RotationStrategyInterface
{

    public function getType(): RotateMode
    {
        return RotateMode::TIME;
    }

    public function shouldRotate(Domain $domain): bool
    {
        if (!$domain->getLastUsedAt()) {
            return false;
        }

        $expiresAt = (clone $domain->getLastUsedAt())->modify("+{$domain->getTimeLimit()} minutes");

        return $expiresAt <= Utils::nowTime();
    }

    /**
     * Intentionally a no-op: in this mode the window runs from the moment the
     * domain became current, so a payment must not extend it. What starts the
     * window is DomainRotationService::rotate() touching the incoming domain.
     */
    public function applyUsage(Domain $domain, float $amount = 0.00): void
    {
    }

    /**
     * Also a no-op: the outgoing domain keeps its last_used_at, and the new one
     * is touched by the caller.
     */
    public function onRotate(Domain $domain): void
    {
    }
}
