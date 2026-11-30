<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager;

use ImperaTagadaProHeadless\Core\Contract\LoggerInterface;
use ImperaTagadaProHeadless\Core\Support\Logger;
use ImperaTagadaProHeadless\Core\Support\Utils;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy\RotationStrategyInterface;
use DomainException;
use DateTimeImmutable;


final class DomainRotationService
{


    public function __construct(
        private WpDbDomainRepository $repository,
        private RotationStrategyInterface $strategy,
        private LoggerInterface $logger
    )
    {}


    public function getCurrentlyUsedDomain(): Domain
    {
        $current = $this->getCurrentDomain();

        return $this->strategy->shouldRotate($current) ? $this->rotate($current): $current;
    }

    /**
     * Read-only counterpart of getCurrentlyUsedDomain(): never rotates, never
     * writes, and returns null instead of throwing on an empty pool.
     *
     * For anything that only displays the current state — the settings screen
     * reads this so that opening a page cannot rotate a live domain.
     */
    public function peekCurrentDomain(): ?Domain
    {
        return $this->repository->findLastUsed();
    }

    public function paymentProcess(string $domainName, float $amount = 0.00): void
    {
        $domain = $this->repository->findByDomain($domainName);

        if (!$domain) {
            $this->logger->error("DomainRotationService::paymentProcess -> Domain $domainName not found");
            //Notification;
            throw new DomainException(
                sprintf('DomainRotationService::paymentProcess -> Domain %s not found', $domainName)
            );
        }
        else{
            $this->strategy->applyUsage($domain, $amount);

            $this->repository->save($domain);
        }

    }

    public function forceRotate(): Domain
    {
        return $this->rotate($this->getCurrentDomain());
    }

    private function rotate(Domain $current): Domain
    {

        $this->strategy->onRotate($current);

        $this->repository->save($current);

        $next = $this->repository->findNextAvailable($current);

        if (!$next) {
            //Notification;
            throw new DomainException(
                'Unable to find next available domain.'
            );
        }

        $this->logger->info(
            sprintf(
                'Domain rotated from [%s] to [%s]',
                $current->getDomain(),
                $next->getDomain()
            )
        );

        $next->touch();
        $this->repository->save($next);

        return $next;
    }

    private function getCurrentDomain(): Domain
    {
        $domain = $this->repository->findLastUsed();

        if (!$domain) {
            //Notification;
            throw new DomainException(
                'No active domains found.'
            );
        }

        return $domain;
    }


}
