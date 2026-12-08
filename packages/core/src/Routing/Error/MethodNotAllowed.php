<?php

declare(strict_types=1);

namespace Plumber\Routing\Error;

use Plumber\Http\Enum\Method;

/**
 * The path matched, the method didn't.
 */
final readonly class MethodNotAllowed
{
    /**
     * @param non-empty-list<Method> $allowed every method the path answers, HEAD included where GET is
     */
    public function __construct(
        public Method $method,
        public string $path,
        public array $allowed,
    ) {}
}
