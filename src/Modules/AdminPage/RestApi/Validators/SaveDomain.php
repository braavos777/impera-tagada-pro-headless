<?php

/**
 * @author Artem <gammaironak@gmail.com>
 * @date 28.05.2026
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators;

use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractValidatorMiddleware;
use WP_REST_Request;

final class SaveDomain extends AbstractValidatorMiddleware
{

    protected function getRules(WP_REST_Request $request): array
    {

        $method = $request->get_method();
        $rules = [];

        // The proxy domain and its key come only from a connection string
        // (contract v1, 3.2); DomainRoute parses it. On an update an empty
        // one keeps the domain and its key.
        $connection = self::stringType()->length(1, 2048);

        if ($method === 'POST') {
            $rules['id'] = self::intVal()->greaterThan(0);
            $rules['connection'] = self::optional($connection);
            $rules['is_active'] = self::optional(self::boolVal());
        }

        if ($method === 'PUT') {
            $rules['connection'] = $connection;
        }

        $rules['time_limit']    = self::optional(self::intVal()->greaterThan(0));
        $rules['payment_limit'] = self::optional(self::intVal()->greaterThan(0));
        $rules['amount_limit']  = self::optional(self::numericVal()->greaterThan(0.00));

        return $rules;

    }
}
