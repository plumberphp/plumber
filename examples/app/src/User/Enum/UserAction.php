<?php

declare(strict_types=1);

namespace App\User\Enum;

/**
 * What can happen to an account: the events of UserLifecycle, and the last segment of POST /v1/users/{id}/{action}.
 */
enum UserAction: string
{
    case Suspend = 'suspend';
    case Reactivate = 'reactivate';
    case Close = 'close';
}
