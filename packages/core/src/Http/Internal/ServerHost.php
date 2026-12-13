<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use function is_numeric;
use function is_string;
use function preg_match;
use function substr_count;

/**
 * Picks host and port for a request from `$_SERVER`: a well-formed HTTP_HOST, else SERVER_NAME (with SERVER_PORT),
 * else `localhost`.
 *
 * @internal
 */
final class ServerHost
{
    private const string HOST = '/^(?<host>\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._~%!$&\'()*+,;=-]+)(?::(?<port>[0-9]{1,5}))?$/D';

    /**
     * @param array<string, mixed> $server
     *
     * @return array{string, ?int}
     */
    public static function from(array $server): array
    {
        foreach (['HTTP_HOST', 'SERVER_NAME'] as $key) {
            $value = $server[$key] ?? null;

            // The regex splits off the port; UriSyntax has the final say, so a host taken here is one Uri accepts.
            if (is_string($value) && $key === 'SERVER_NAME' && substr_count($value, ':') > 1 && $value[0] !== '[') {
                $value = "[{$value}]"; // bare IPv6 literal
            }

            if (!is_string($value) || preg_match(self::HOST, $value, $m) !== 1 || !UriSyntax::isHost($m['host'])) {
                continue;
            }

            $serverPort = $server['SERVER_PORT'] ?? null;
            $port = match (true) {
                ($m['port'] ?? '') !== '' => (int) $m['port'],
                $key === 'SERVER_NAME' && is_numeric($serverPort) => (int) $serverPort,
                default => null,
            };

            return [$m['host'], $port !== null && $port >= 1 && $port <= UriSyntax::MAX_PORT ? $port : null];
        }

        return ['localhost', null];
    }
}
