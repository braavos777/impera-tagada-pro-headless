<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators;

use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractValidatorMiddleware;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;
use WP_REST_Request;

final class UpdateRotateMode extends AbstractValidatorMiddleware
{

    protected function getRules(WP_REST_Request $request): array
    {
        $allowedModes = array_map(fn($case) => $case->value, RotateMode::cases());

        return [
            'mode' => self::stringType()->notEmpty()->in($allowedModes),
        ];
    }
}
