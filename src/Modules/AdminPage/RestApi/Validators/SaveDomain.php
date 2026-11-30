<?php

/**
 * @author Artem <gammaironak@gmail.com>
 * @date 28.05.2026
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators;

use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractValidatorMiddleware;
use ImperaTagadaProHeadless\Modules\ProxyManager\Domain\Domain;
use WP_REST_Request;

final class SaveDomain extends AbstractValidatorMiddleware
{

    protected function getRules(WP_REST_Request $request): array
    {

        $method = $request->get_method();
        $rules = [];

        // The key issued for this shop on that proxy ("Shop keys"). On an
        // update an empty secret keeps the stored one.
        $keyId  = self::stringType()->regex(Domain::KEY_ID_PATTERN);
        $secret = self::stringType()->length(Domain::MIN_SECRET_LENGTH, 256)->noWhitespace();

        if ($method === 'POST') {
            $rules['id'] = self::intVal()->greaterThan(0);
            $rules['domain'] = self::optional(self::stringType()->notEmpty()->domain());
            $rules['key_id'] = self::optional($keyId);
            $rules['secret'] = self::optional($secret);
            $rules['is_active'] = self::optional(self::boolVal());
        }

        if ($method === 'PUT') {
            $rules['domain'] = self::stringType()->notEmpty()->domain();
            $rules['key_id'] = $keyId;
            $rules['secret'] = $secret;
        }

        $rules['time_limit']    = self::optional(self::intVal()->greaterThan(0));
        $rules['payment_limit'] = self::optional(self::intVal()->greaterThan(0));
        $rules['amount_limit']  = self::optional(self::numericVal()->greaterThan(0.00));

        return $rules;

    }
}
