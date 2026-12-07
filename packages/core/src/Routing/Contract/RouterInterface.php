<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Contract;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Error\MethodNotAllowed;
use NandorDudas\Plumber\Routing\Error\RouteNotFound;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;
use NandorDudas\Result\Result;

/**
 * The seam between request routing and URL generation, and whatever holds the routes.
 */
interface RouterInterface
{
    /**
     * @param string $path the percent-encoded request path
     *
     * @return Result<RouteMatch, RouteNotFound|MethodNotAllowed>
     */
    #[\NoDiscard]
    public function match(Method $method, string $path): Result;

    /**
     * @param array<string, scalar|\Stringable> $params unknown keys become the query string
     *
     * @throws InvalidArgumentException on an unknown name or a missing parameter.
     */
    public function url(string $name, array $params = []): string;
}
