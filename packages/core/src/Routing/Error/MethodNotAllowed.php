<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Error;

use NandorDudas\Plumber\Http\Enum\Method;

/**
 * The path matched, the method didn't.
 */
final readonly class MethodNotAllowed
{
    /**
     * @param non-empty-list<Method> $allowed
     */
    public function __construct(
        public Method $method,
        public string $path,
        public array $allowed,
    ) {}
}
