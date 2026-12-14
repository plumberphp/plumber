<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use Plumber\Http\ValueObject\Headers;

use function array_keys;
use function base64_encode;
use function is_string;
use function preg_grep;
use function strtr;
use function substr;
use function trim;
use function ucwords;

/**
 * Recovers request headers from CGI-style `$_SERVER` entries.
 *
 * @internal
 */
final class ServerHeaders
{
    private const string UPPER_SNAKE = '_ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const string LOWER_KEBAB = '-abcdefghijklmnopqrstuvwxyz';

    private const string HEADER_KEY = '/^(?:HTTP_|CONTENT_(?:TYPE|LENGTH)\z)/';

    /**
     * `Host` is skipped (it is derived from the request URI) and so is `HTTP_PROXY` (httpoxy). A header that is not
     * valid HTTP is dropped, never thrown: this is client input. Name, casing and value are settled in this one pass.
     *
     * @param array<array-key, mixed> $server
     * @param string $host the Host header, taken from the request URI and put first: the request then has no copy of
     *                     its headers to make for it
     */
    public static function from(array $server, string $host = ''): Headers
    {
        // Host first, then Authorization's slot (dropped below if nothing fills it), then the rest in $_SERVER order:
        // the entries are never rebuilt to move one to the front.
        $entries = $host === '' ? ['authorization' => null] : ['host' => ['Host', [$host]], 'authorization' => null];
        $authorized = false;

        // $_SERVER holds every environment variable too (50 entries and more under FrankenPHP), and few of them are
        // headers: preg_grep() picks those in C, a PHP loop over all of them cost a request about 3 µs.
        // Keys can be ints ($_SERVER is writable): those never match, so a key here is a string.
        /** @var list<string>|false $keys */
        $keys = preg_grep(self::HEADER_KEY, array_keys($server));
        foreach ($keys === false ? [] : $keys as $key) {
            $value = $server[$key];
            if (!is_string($value) || $key === 'HTTP_HOST' || $key === 'HTTP_PROXY') {
                continue;
            }

            if ($key[0] === 'H') {
                $name = substr($key, offset: 5); // HTTP_
            } elseif ($value === '') {
                continue; // an empty CONTENT_TYPE or CONTENT_LENGTH is the SAPI's default, not a header
            } else {
                $name = $key;
            }

            $lower = strtr($name, self::UPPER_SNAKE, self::LOWER_KEBAB);
            $authorized = $authorized || $lower === 'authorization'; // even an invalid one: no other credentials then
            $value = trim($value, characters: " \t");

            // The Host entry is the URI's: a lookalike key ("HTTP_hOST") must not replace it.
            if (($host === '' || $lower !== 'host') && Headers::isToken($lower) && Headers::isValue($value)) {
                $entries[$lower] = [ucwords($lower, separators: '-'), [$value]];
            }
        }

        // Without an Authorization header, it is recovered from what the web server made of it.
        if (!$authorized) {
            $recovered = self::authorization($server);
            $recovered = $recovered === null ? null : trim($recovered, characters: " \t");

            if ($recovered !== null && Headers::isValue($recovered)) {
                $entries['authorization'] = ['Authorization', [$recovered]];
            }
        }

        if ($entries['authorization'] === null) {
            unset($entries['authorization']);
        }

        /** @var array<string, array{0: string, 1: list<string>}> $entries */
        return Headers::fromEntries($entries);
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
