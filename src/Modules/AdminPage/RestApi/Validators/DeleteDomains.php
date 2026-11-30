<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators;

use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractValidatorMiddleware;
use WP_REST_Request;

final class DeleteDomains extends AbstractValidatorMiddleware
{

    protected function getRules(WP_REST_Request $request): array
    {
        return [
            'ids' => self::arrayType()->notEmpty()->each(self::intVal()->greaterThan(0)),
        ];
    }
}
