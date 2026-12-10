<?php

declare(strict_types=1);

namespace Plumber\Codegen\Error;

/**
 * The input can't be turned into constants; fix the source and run again.
 */
final readonly class GenerationFailed
{
    public function __construct(
        public string $message,
    ) {}
}
