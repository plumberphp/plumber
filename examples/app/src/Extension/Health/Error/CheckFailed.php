<?php

declare(strict_types=1);

namespace App\Extension\Health\Error;

final readonly class CheckFailed
{
    public function __construct(
        // Goes into the response: what failed, never a credential or a connection string.
        public string $output,
    ) {}
}
