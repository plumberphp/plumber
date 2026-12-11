<?php

declare(strict_types=1);

namespace App\User\Event;

use App\User\Entity\User;

/**
 * Dispatched once a user is stored. Side effects (a welcome email, an audit entry) listen to it instead of
 * growing RegisterUser.
 */
final readonly class UserRegistered
{
    public function __construct(
        public User $user,
    ) {}
}
