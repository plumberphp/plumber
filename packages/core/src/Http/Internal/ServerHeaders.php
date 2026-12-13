<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use function array_keys;
use function base64_encode;
use function is_string;
use function preg_grep;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function substr;
use function ucwords;

/**
 * Recovers request headers from CGI-style `$_SERVER` entries.
 *
 * @internal
 */
final class ServerHeaders
{
    private const string HEADER_KEY = '/^(?:HTTP_|CONTENT_(?:TYPE|LENGTH)\z)/';

    /**
     * `Host` is skipped (it is derived from the request URI) and so is `HTTP_PROXY` (httpoxy).
     *
     * @param array<array-key, mixed> $server
     *
     * @return array<string, string>
     */
    public static function from(array $server): array
    {
        $headers = [];

        // $_SERVER holds every environment variable too (50 entries and more under FrankenPHP), and few of them are
        // headers: preg_grep() picks those in C, a PHP loop over all of them cost a request about 3 µs.
        // Keys can be ints ($_SERVER is writable): those never match.
        $keys = preg_grep(self::HEADER_KEY, array_keys($server));
        foreach ($keys === false ? [] : $keys as $key) {
            $value = $server[$key];
            if (!is_string($value) || $key === 'HTTP_HOST' || $key === 'HTTP_PROXY') {
                continue;
            }

            $name = str_starts_with((string) $key, 'HTTP_') ? substr((string) $key, offset: 5) : (string) $key;
            if ($name === $key && $value === '') {
                continue; // an empty CONTENT_TYPE or CONTENT_LENGTH is the SAPI's default, not a header
            }

            $headers[ucwords(strtolower(str_replace(search: '_', replace: '-', subject: $name)), separators: '-')] =
                $value;
        }

        $authorization = $headers['Authorization'] ?? self::authorization($server);

        return $authorization === null ? $headers : ['Authorization' => $authorization] + $headers;
    }

    /**
     * Some SAPIs strip the Authorization header and expose it under other names.
     *
     * @param array<array-key, mixed> $server
     */
    private static function authorization(array $server): ?string
    {
        $redirected = $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        $user = $server['PHP_AUTH_USER'] ?? null;
        $password = $server['PHP_AUTH_PW'] ?? '';
        $digest = $server['PHP_AUTH_DIGEST'] ?? null;

        return match (true) {
            is_string($redirected) && $redirected !== '' => $redirected,
            is_string($user) => 'Basic ' . base64_encode($user . ':' . (is_string($password) ? $password : '')),
            is_string($digest) && $digest !== '' => 'Digest ' . $digest,
            default => null,
        };
    }
}
