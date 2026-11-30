<?php

/**
 * @author Artem <gammaironak@gmail.com>
 * @date 29.05.2026
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Sanitizers;

use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractSanitizationMiddleware;
use WP_REST_Request;

class SaveDomainSanitizer extends AbstractSanitizationMiddleware
{

    protected function getRules(WP_REST_Request $request): array
    {

        $rules = [
            'domain' => 'text',
            'key_id' => 'text',
            'time_limit' => 'int',
            'payment_limit' => 'int',
            'amount_limit' => 'float',
        ];

        if ($request->get_method() === 'POST') {
            $rules['id'] = 'int';
        }

        return $rules;
    }
}
