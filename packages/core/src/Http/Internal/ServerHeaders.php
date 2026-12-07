<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Internal;

use function base64_encode;
use function is_string;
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

        foreach ($server as $key => $value) {
            // $_SERVER is writable, so its keys can be ints.
            if (!is_string($key) || !is_string($value)) {
                continue;
            }

            $name = match (true) {
                $key === 'HTTP_HOST', $key === 'HTTP_PROXY' => null,
                str_starts_with($key, 'HTTP_') => substr($key, offset: 5),
                ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') && $value !== '' => $key,
                default => null,
            };

            if ($name !== null) {
                $headers[ucwords(strtolower(str_replace(search: '_', replace: '-', subject: $name)), separators: '-')] =
                    $value;
            }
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
