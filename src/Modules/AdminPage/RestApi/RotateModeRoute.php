<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\AdminPage\RestApi;

use ImperaTagadaProHeadless\Core\Config\OptionKey;
use ImperaTagadaProHeadless\Core\ImperaMain;
use ImperaTagadaProHeadless\Core\RestApi\Action;
use ImperaTagadaProHeadless\Core\RestApi\Contract\AbstractRoute;
use ImperaTagadaProHeadless\Modules\AdminPage\RestApi\Validators\UpdateRotateMode;
use ImperaTagadaProHeadless\Modules\ProxyManager\Enums\RotateMode;
use WP_REST_Request;
use WP_REST_Response;

class RotateModeRoute extends AbstractRoute
{
    const BASE_URL = '/rotate-mode';

    public function defineActions(): array
    {
        return [
            //Rotate Mode
            Action::get(self::BASE_URL, [$this, 'get']),//Get All Rotate Mode
            Action::post(self::BASE_URL, [$this, 'update'])->middleware(new UpdateRotateMode()),
        ];
    }

    public function get(WP_REST_Request $request): WP_REST_Response
    {

        $rotateMode = get_option(ImperaMain::config()->option(OptionKey::RotateMode), RotateMode::TIME->value);

        return new WP_REST_Response([
            'mode' => $rotateMode,
            'rotate_modes' => RotateMode::asOptionsArray()
        ]);
    }

    public function update(WP_REST_Request $request): WP_REST_Response
    {
        $option = ImperaMain::config()->option(OptionKey::RotateMode);

        update_option($option, $request->get_param('mode'));

        $rotateMode = get_option($option, RotateMode::TIME->value);

        return new WP_REST_Response([
            'mode' => $rotateMode
        ]);
    }

    public function permissionCallback(WP_REST_Request $request): bool
    {
        return current_user_can('manage_options');
    }
}
