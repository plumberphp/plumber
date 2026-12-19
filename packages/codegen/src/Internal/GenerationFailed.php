<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

/**
 * The input can't be turned into constants; fix the source and run again.
 *
 * @internal
 */
final readonly class GenerationFailed
{
    public function __construct(
        public string $message,
    ) {}
}
