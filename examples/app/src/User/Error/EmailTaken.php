<?php

declare(strict_types=1);

namespace App\User\Error;

final readonly class EmailTaken
{
    public function __construct(
        public string $email,
    ) {}
}
