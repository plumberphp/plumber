<?php

declare(strict_types=1);

namespace Plumber\Routing;

use Closure;
use InvalidArgumentException;
use Plumber\Http\Enum\Method;
use Plumber\Routing\Internal\CompiledPath;
use Plumber\Routing\Internal\PathCompiler;
use Plumber\Routing\Internal\PathSyntax;
use Psr\Http\Server\MiddlewareInterface;
use Stringable;

/**
 * A registered route. Path syntax: `/users/{id}`, `/users/{id:\d+}`, optional `/posts/{slug?}` (with a constraint:
 * `{year?:\d{4}}`), catch-all `/files/{path:.+}`. Matching runs on the percent-encoded path; values are decoded.
 *
 * @phpstan-type Handler Closure|array{class-string, non-empty-string}|class-string
 * @phpstan-type MiddlewareSpec MiddlewareInterface|Closure(\Psr\Http\Message\ServerRequestInterface, \Psr\Http\Server\RequestHandlerInterface): \Psr\Http\Message\ResponseInterface|class-string<MiddlewareInterface>
 */
final class RouteDefinition
{
    public private(set) ?string $name = null;

    /** @var list<MiddlewareSpec> */
    public private(set) array $middleware;

    /** @internal for Routing\Internal\MethodTable and Partition; its type is not public API */
    public CompiledPath $compiled {
        get => $this->compiledPath ??= CompiledPath::literal($this->path);
    }

    /**
     * Compiled at registration for a route with placeholders. A static route is found by its path text alone, so
     * its regex is built only if something asks for it: an app with hundreds of static routes keeps none of them.
     */
    private ?CompiledPath $compiledPath = null;

    /** @internal whether the path has no placeholders, so a lookup by its text finds it */
    public readonly bool $isStatic;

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
        $this->isStatic = !str_contains($path, '{');
        $this->compiledPath = $this->isStatic ? null : PathCompiler::compile($path);
        if ($this->isStatic) {
            PathSyntax::assertLiteral($path, $path); // an invalid path still fails at registration
        }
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
        $found = PathCompiler::match($this->compiled->regex, $path, $matches);
        if (!$found && $path === '/') {
            $found = PathCompiler::match($this->compiled->regex, '', $matches);
        }

        return $found ? $this->compiled->namedValues($matches) : null;
    }

    /**
     * @param array<string, scalar|\Stringable> $params unknown keys become the query string
     *
     * @throws InvalidArgumentException on a missing or empty required parameter.
     */
    public function url(array $params = []): string
    {
        $url = '';
        $offset = 0;
        foreach (PathCompiler::placeholders($this->path) as $placeholder) {
            $url .= substr($this->path, $offset, $placeholder['start'] - $offset);
            $offset = $placeholder['start'] + $placeholder['length'];
            $name = $placeholder['name'];
            $given = array_key_exists($name, $params);
            $value = $given ? (string) $params[$name] : '';
            unset($params[$name]);

            // An empty optional placeholder is an omitted one, with its slash: "/posts/" is not "/posts".
            if ($value === '') {
                $url .= $placeholder['optional']
                    ? ''
                    : throw new InvalidArgumentException(
                        $given ? "Route parameter {$name} must not be empty." : "Missing route parameter {$name}.",
                    );
                continue;
            }

            // A constrained placeholder such as {path:.+} may span segments, so keep its slashes.
            $segments = $placeholder['pattern'] === null
                ? self::encode($value)
                : implode('/', array_map(self::encode(...), explode('/', $value)));

            // At the start of the path a leading slash of the value would make "//host/…", which a browser takes
            // for another origin; "%2F" is the same value (the router decodes it back).
            if ($url === '' && str_starts_with($segments, '/')) {
                $segments = '%2F' . substr($segments, offset: 1);
            }

            $url .= $placeholder['slash'] . $segments;
        }

        $url .= substr($this->path, $offset);
        if ($url === '') {
            $url = '/';
        }

        if ($params === []) {
            return $url;
        }

        // http_build_query() reads an object's public properties, not __toString(): stringify here, as for a path
        // parameter.
        $query = array_map(static fn(mixed $v): mixed => $v instanceof Stringable ? (string) $v : $v, $params);

        return $url . '?' . http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * One path segment, encoded. A dot segment is encoded too: "/a/../b" resolves to "/b" wherever the URL goes,
     * while "%2E%2E" stays a value (the router decodes it back).
     */
    private static function encode(string $value): string
    {
        return match ($value) {
            '.' => '%2E',
            '..' => '%2E%2E',
            default => rawurlencode($value),
        };
    }
}
