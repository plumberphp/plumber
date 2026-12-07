<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Internal;

use function is_numeric;
use function is_string;
use function preg_match;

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

            if (!is_string($value) || preg_match(self::HOST, $value, $m) !== 1) {
                continue;
            }

            $serverPort = $server['SERVER_PORT'] ?? null;
            $port = match (true) {
                ($m['port'] ?? '') !== '' => (int) $m['port'],
                $key === 'SERVER_NAME' && is_numeric($serverPort) => (int) $serverPort,
                default => null,
            };

            return [$m['host'], $port !== null && $port <= UriSyntax::MAX_PORT ? $port : null];
        }

        return ['localhost', null];
    }
}
