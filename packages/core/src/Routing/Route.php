<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing;

use Closure;
use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Method;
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
    private const string PLACEHOLDER = '~(?<slash>/?)\{(?<name>\w+)(?<optional>\?)?(?::(?<pattern>(?:[^{}]++|\{[^{}]*\})+))?\}~';

    // A delimiter that cannot occur in a user's constraint.
    private const string DELIMITER = "\x01";

    public private(set) ?string $name = null;

    /** @var list<MiddlewareSpec> */
    public private(set) array $middleware;

    public readonly string $regex;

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
        $this->regex = self::compile($path);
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
            preg_match($this->regex, $path, $matches, PREG_UNMATCHED_AS_NULL) === 1
            || $path === '/'
            && preg_match($this->regex, subject: '', matches: $matches, flags: PREG_UNMATCHED_AS_NULL) === 1;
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
        foreach (self::placeholders($this->path) as $placeholder) {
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

    private static function compile(string $path): string
    {
        $regex = '';
        $offset = 0;
        $names = [];
        foreach (self::placeholders($path) as $placeholder) {
            if (in_array($placeholder['name'], $names, strict: true)) {
                throw new InvalidArgumentException(
                    "Invalid route pattern {$path}: duplicate parameter {$placeholder['name']}.",
                );
            }

            $names[] = $placeholder['name'];
            $regex .= preg_quote(substr($path, $offset, $placeholder['start'] - $offset), self::DELIMITER);
            $offset = $placeholder['start'] + $placeholder['length'];
            $group = sprintf(
                '%s(?P<%s>%s)',
                $placeholder['slash'] === '' ? '' : '/',
                $placeholder['name'],
                $placeholder['pattern'] ?? '[^/]+',
            );
            $regex .= $placeholder['optional'] ? "(?:{$group})?" : $group;
        }

        // D: a trailing "\n" must not satisfy "$".
        $regex =
            self::DELIMITER
            . '^'
            . $regex
            . preg_quote(substr($path, $offset), self::DELIMITER)
            . '$'
            . self::DELIMITER
            . 'D';

        // Compile once now, so a broken pattern fails at registration, not on a request.
        // @mago-expect lint:no-error-control-operator
        if (@preg_match($regex, subject: '') === false) {
            throw new InvalidArgumentException("Invalid route pattern {$path}: " . preg_last_error_msg());
        }

        return $regex;
    }

    /**
     * @return list<array{start: int, length: int, slash: string, name: string, pattern: ?string, optional: bool}>
     */
    private static function placeholders(string $path): array
    {
        $matches = [];
        preg_match_all(
            self::PLACEHOLDER,
            $path,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        return array_map(
            /**
             * @param array<array-key, array{0: ?string, 1: int}> $match
             *
             * @return array{start: int, length: int, slash: string, name: string, pattern: ?string, optional: bool}
             */
            static fn(array $match): array => [
                'start' => (int) $match[0][1],
                'length' => strlen((string) $match[0][0]),
                'slash' => (string) $match['slash'][0],
                'name' => (string) $match['name'][0],
                'pattern' => $match['pattern'][0] ?? null,
                'optional' => ($match['optional'][0] ?? null) !== null,
            ],
            $matches,
        );
    }
}
