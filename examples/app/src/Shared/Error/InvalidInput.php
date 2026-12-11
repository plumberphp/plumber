<?php

declare(strict_types=1);

namespace App\Shared\Error;

final readonly class InvalidInput
{
    /**
     * @param non-empty-array<string, string> $errors field => message
     */
    public function __construct(
        public array $errors,
    ) {}
}
