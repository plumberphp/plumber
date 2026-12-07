<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing;

use Closure;
use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Internal\CompiledPath;
use NandorDudas\Plumber\Routing\Internal\PathCompiler;
use Psr\Http\Server\MiddlewareInterface;

/**
 * A registered route. Path syntax: `/users/{id}`, `/users/{id:\d+}`, optional `/posts/{slug?}` (with a constraint:
 * `{year?:\d{4}}`), catch-all `/files/{path:.+}`. Matching runs on the percent-encoded path; values are decoded.
 *
 * @phpstan-type Handler Closure|array{class-string, non-empty-string}|class-string
 * @phpstan-type MiddlewareSpec MiddlewareInterface|Closure(\Psr\Http\Message\ServerRequestInterface, \Psr\Http\Server\RequestHandlerInterface): \Psr\Http\Message\ResponseInterface|class-string<MiddlewareInterface>
 */
final class Route
{
    public private(set) ?string $name = null;

    /** @var list<MiddlewareSpec> */
    public private(set) array $middleware;

    public readonly CompiledPath $compiled;

    /**
     * @param non-empty-list<Method> $methods
     * @param Handler $handler
     * @param list<MiddlewareSpec> $middleware
     *
     * @throws InvalidArgumentException on an invalid path pattern.
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $path,
        public readonly Closure|array|string $handler,
        array $middleware = [],
    ) {
        $this->middleware = $middleware;
        $this->compiled = PathCompiler::compile($path);
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @param MiddlewareSpec ...$middleware
     */
    public function middleware(MiddlewareInterface|Closure|string ...$middleware): static
    {
        $this->middleware = [...$this->middleware, ...array_values($middleware)];

        return $this;
    }

    public function allows(Method $method): bool
    {
        return (
            in_array($method, $this->methods, strict: true)
            || $method === Method::Head
            && in_array(Method::Get, $this->methods, strict: true)
        );
    }

    /**
     * @return array<string, string>|null the decoded parameters, or null when the path doesn't match
     */
    public function matches(string $path): ?array
    {
        $matches = [];
        // "/" also reaches a route whose segments are all optional ("/{page?}"), which compiles to an empty path.
        $found =
            PathCompiler::match($this->compiled->regex, $path, $matches)
            || $path === '/' && PathCompiler::match($this->compiled->regex, '', $matches);
        if (!$found) {
            return null;
        }

        $params = [];
        foreach ($matches as $key => $value) {
            if (!is_string($key) || $value === null) {
                continue;
            }

            $params[$key] = rawurldecode($value);
        }

        return $params;
    }

    /**
     * @param array<string, scalar|\Stringable> $params unknown keys become the query string
     *
     * @throws InvalidArgumentException on a missing required parameter.
     */
    public function url(array $params = []): string
    {
        $url = '';
        $offset = 0;
        foreach (PathCompiler::placeholders($this->path) as $placeholder) {
            $url .= substr($this->path, $offset, $placeholder['start'] - $offset);
            $offset = $placeholder['start'] + $placeholder['length'];
            $name = $placeholder['name'];
            if (!array_key_exists($name, $params)) {
                $url .= $placeholder['optional']
                    ? ''
                    : throw new InvalidArgumentException("Missing route parameter {$name}.");
                continue;
            }

            $value = (string) $params[$name];
            if ($value === '' && !$placeholder['optional']) {
                throw new InvalidArgumentException("Route parameter {$name} must not be empty.");
            }

            // A constrained placeholder such as {path:.+} may span segments, so keep its slashes.
            $url .=
                $placeholder['slash']
                . (
                    $placeholder['pattern'] === null
                        ? rawurlencode($value)
                        : implode('/', array_map(rawurlencode(...), explode('/', $value)))
                );
            unset($params[$name]);
        }

        $url .= substr($this->path, $offset);
        if ($url === '') {
            $url = '/';
        }

        return $params === [] ? $url : $url . '?' . http_build_query($params, encoding_type: PHP_QUERY_RFC3986);
    }
}
