<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi;

use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\RestApi\ApiEndpointsRegister;

final class RouteRegister extends ApiEndpointsRegister
{

    protected function getRoutes(): array
    {
       return [
           DomainRoute::class,
           RotateModeRoute::class,
       ];
    }

    protected function restNamespace(): string
    {
        return ImperaMain::config()->restNamespace;
    }
}