<?php

/**
 * @author Artem <gammaironak@gmail.com>
 */
declare(strict_types=1);

namespace ImperaTagadaProHeadless\Core\Config;

/**
 * WP option names, stored as the suffix only. See MetaKey for why.
 */
enum OptionKey: string
{
    case RotateMode = 'rotate_mode';
    case SharedKey  = 'shared_key';
    case DbVersion  = 'db_version';
}
