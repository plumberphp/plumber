<?php

declare(strict_types=1);

namespace App\Task\Error;

final readonly class InvalidTask
{
    /**
     * @param non-empty-array<string, string> $errors field => message
     */
    public function __construct(
        public array $errors,
    ) {}
}
