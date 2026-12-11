<?php

declare(strict_types=1);

namespace App\User\Enum;

/**
 * Where an account is in its lifecycle. UserLifecycle says which UserAction moves it where.
 */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';
}
