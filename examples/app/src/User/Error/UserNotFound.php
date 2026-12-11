<?php

declare(strict_types=1);

namespace App\User\Error;

final readonly class UserNotFound
{
    public function __construct(
        public int $id,
    ) {}
}
