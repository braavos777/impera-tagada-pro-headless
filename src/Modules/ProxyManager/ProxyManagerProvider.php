<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager;

use ImperaTagadaProHeadless\Core\Config\OptionKey;
use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\Container;
use ImperaTagadaProHeadless\Core\Contract\LoggerInterface;
use ImperaTagadaProHeadless\Core\Contract\ProviderInterface;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\WpDbDomainRepository;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;
use ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy\RotationStrategyFactory;
use ImperaTagadaProHeadless\Modules\ProxyManager\RotateStrategy\RotationStrategyInterface;

final class ProxyManagerProvider implements ProviderInterface
{

    public function register(Container $container): void
    {
        $container->singleton(RotationStrategyInterface::class, function (Container $container) {
            $option = $container->get(PluginConfig::class)->option(OptionKey::RotateMode);
            $savedModeStr  = get_option($option, RotateMode::TIME->value);
            $RotateMode = RotateMode::tryFrom($savedModeStr) ?? RotateMode::TIME;
            return RotationStrategyFactory::create($RotateMode);
        });

        $container->singleton(
            WpDbDomainRepository::class,
            fn (Container $container) => new WpDbDomainRepository($container->get(PluginConfig::class))
        );

        $container->bind(DomainRotationService::class, function (Container $container) {
            return new DomainRotationService(
                $container->get(WpDbDomainRepository::class),
                $container->get(RotationStrategyInterface::class),
                $container->get(LoggerInterface::class)
            );
        });
    }

    public function boot(Container $container): void
    {

    }

}
