<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage;


use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use ImperaTagadaProHeadless\Core\Container;
use ImperaTagadaProHeadless\Core\Contract\ProviderInterface;
use ImperaTagadaProHeadless\Modules\AdminPage\Hooks\Actions\AssetsRegister;
use ImperaTagadaProHeadless\Modules\AdminPage\RestApi\RouteRegister;
use ImperaTagadaProHeadless\Modules\AdminPage\UseCases\AdminPageBuilder;


final class AdminPageProvider implements ProviderInterface
{

    public function register(Container $container): void
    {


    }

    public function boot(Container $container): void
    {
        /** @var PluginConfig $config */
        $config = $container->get(PluginConfig::class);

        //Register Rest API Route fore page settings
        new RouteRegister();
        //Register Assets
        new AssetsRegister($config);
        //Build Page
        new AdminPageBuilder($config);
    }

}