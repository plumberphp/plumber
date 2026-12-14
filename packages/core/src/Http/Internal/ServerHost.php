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
    /** A reg-name host and its port in one anchored match, no Uri::parse. Possessive over disjoint alternatives: no backtracking. */
    private const string REG_NAME = '/^(?<host>(?:[A-Za-z0-9._~!$&\'()*+,;=-]|%[0-9A-Fa-f]{2})++)(?::(?<port>[0-9]{1,5}))?$/D';

    /** A bracketed IP literal: only its shape is checked here, UriSyntax judges the address. */
    private const string LITERAL = '/^(?<host>\[[0-9A-Fa-f:.]+\])(?::(?<port>[0-9]{1,5}))?$/D';

    /**
     * @param array<string, mixed> $server
     *
     * @return array{string, ?int}
     */
    public static function from(array $server): array
    {
        foreach (['HTTP_HOST', 'SERVER_NAME'] as $key) {
            $value = $server[$key] ?? null;

            if (is_string($value) && $key === 'SERVER_NAME' && substr_count($value, ':') > 1 && $value[0] !== '[') {
                $value = "[{$value}]"; // bare IPv6 literal
            }

            // The regexes split off the port. A reg-name they match is one Uri accepts; a bracketed literal still
            // goes through UriSyntax, which has the final say.
            $valid =
                is_string($value)
                && (
                    preg_match(self::REG_NAME, $value, $m) === 1
                    || preg_match(self::LITERAL, $value, $m) === 1
                    && UriSyntax::isHost($m['host'])
                );

            if (!$valid) {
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
