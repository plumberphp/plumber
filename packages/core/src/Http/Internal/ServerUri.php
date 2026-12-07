<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Internal;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Http\Message\Uri;
use Psr\Http\Message\UriInterface;

use function is_string;
use function preg_match;
use function str_starts_with;
use function strtolower;

/**
 * Reconstructs the request URI from `$_SERVER`. Never throws: an unusable Host falls back to SERVER_NAME and then
 * `localhost`, an unusable request target to `/`.
 *
 * @internal
 */
final readonly class ServerUri
{
    public function __construct(
        private HttpFactory $factory,
    ) {}

    /**
     * @param array<string, mixed> $server
     */
    public function from(array $server): UriInterface
    {
        $https = $server['HTTPS'] ?? '';
        $secure = is_string($https) && $https !== '' && strtolower($https) !== 'off';
        [$host, $port] = ServerHost::from($server);
        [$path, $query] = $this->target($server);

        // ServerHost has validated host and port, so only path and query still need encoding.
        return Uri::fromValidParts($secure ? 'https' : 'http', strtolower($host), $port, $path, $query);
    }

    /**
     * Splits the request target into path and raw query. Handles origin-form, absolute-form and a missing
     * REQUEST_URI (CLI, tests).
     *
     * @param array<string, mixed> $server
     *
     * @return array{string, string}
     */
    private function target(array $server): array
    {
        $target = $server['REQUEST_URI'] ?? null;

        if (!is_string($target) || $target === '') {
            $script = $server['SCRIPT_NAME'] ?? null;
            $query = $server['QUERY_STRING'] ?? null;

            return [is_string($script) ? $script : '/', is_string($query) ? $query : ''];
        }

        if (!str_starts_with($target, '/') && $target !== '*') {
            return $this->absoluteTarget($target);
        }

        $m = [];
        preg_match('/^([^?#]*)(?:\?([^#]*))?/', $target, $m);

        return [$m[1] ?? '/', $m[2] ?? ''];
    }

    /**
     * @return array{string, string}
     */
    private function absoluteTarget(string $target): array
    {
        try {
            $uri = $this->factory->createUri($target);
        } catch (InvalidArgumentException) {
            return ['/', ''];
        }

        return [$uri->getPath() === '' ? '/' : $uri->getPath(), $uri->getQuery()];
    }
}
