<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use InvalidArgumentException;
use Plumber\Http\Message\Uri;
use Uri\Rfc3986\Uri as Rfc3986Uri;

use function preg_match;
use function preg_replace_callback;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strspn;
use function strtolower;
use function substr;

/**
 * Lenient-in, strict-out RFC 3986 helpers behind {@see Uri}.
 *
 * Characters that may not appear in a path, query or fragment (spaces, `[`, `]`, `"`, non-ASCII...) are
 * percent-encoded and a stray `%` becomes `%25`; valid escapes are never touched, so nothing is double-encoded.
 * The authority is validated and split by PHP's own RFC 3986 parser (ext-uri).
 *
 * @internal
 */
final class UriSyntax
{
    public const string PATH = "/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._~!\$&'()*+,;=:@\\/%]/";

    public const string QUERY = "/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._~!\$&'()*+,;=:@\\/?%]/";

    public const string USER_INFO = "/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._~!\$&'()*+,;=%]/";

    /** Unreserved and sub-delims: what no component ever encodes. `%` is left out, a valid escape needs the regex. */
    private const string PLAIN = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!\$&'()*+,;=";

    /** Per component, the bytes {@see encode()} leaves alone: a value made of these needs no regex. */
    private const array UNCHANGED = [
        self::PATH => self::PLAIN . ':@/',
        self::QUERY => self::PLAIN . ':@/?',
        self::USER_INFO => self::PLAIN,
    ];

    /** The components of the empty URI. */
    public const array EMPTY = [
        'scheme' => '',
        'userInfo' => '',
        'host' => '',
        'port' => null,
        'path' => '',
        'query' => '',
        'fragment' => '',
    ];

    public const int MAX_PORT = 65_535;

    private const string REFERENCE = '/^(?:([^:\/?#]+):)?(?:\/\/([^\/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$/s';

    /**
     * @param self::PATH|self::QUERY|self::USER_INFO $illegal
     */
    public static function encode(string $value, string $illegal): string
    {
        if (strspn($value, self::UNCHANGED[$illegal]) === strlen($value)) {
            return $value;
        }

        return (string) preg_replace_callback(
            $illegal,
            /** @param array<array-key, string> $match */
            static fn(array $match): string => rawurlencode($match[0]),
            $value,
        );
    }

    /**
     * @throws InvalidArgumentException when the string is not a URI reference even after repair
     */
    private static function parse(string $uri): Rfc3986Uri
    {
        $m = [];

        if (preg_match(self::REFERENCE, $uri, $m) !== 1) {
            throw new InvalidArgumentException(sprintf('Unable to parse URI "%s".', $uri));
        }

        $scheme = $m[1] ?? '';
        $rest = $scheme !== '' ? substr($uri, strlen($scheme) + 1) : $uri;
        $query = $m[4] ?? '';
        $fragment = $m[5] ?? '';

        $normalised =
            ($scheme !== '' ? $scheme . ':' : '')
            . (str_starts_with($rest, '//') ? '//' . ($m[2] ?? '') : '')
            . self::encode($m[3] ?? '', self::PATH)
            . ($query !== '' ? '?' . self::encode($query, self::QUERY) : '')
            . ($fragment !== '' ? '#' . self::encode($fragment, self::QUERY) : '');

        $parsed = Rfc3986Uri::parse($normalised);

        if ($parsed === null || ($parsed->getPort() ?? 0) > self::MAX_PORT) {
            throw new InvalidArgumentException(sprintf('Unable to parse URI "%s".', $uri));
        }

        return $parsed;
    }

    /**
     * @return array{scheme: string, userInfo: string, host: string, port: ?int, path: string, query: string, fragment: string}
     *
     * @throws InvalidArgumentException
     */
    public static function components(string $uri): array
    {
        if ($uri === '') {
            return self::EMPTY;
        }

        $parsed = self::parse($uri);

        return [
            'scheme' => strtolower($parsed->getRawScheme() ?? ''),
            'userInfo' => $parsed->getRawUserInfo() ?? '',
            'host' => strtolower($parsed->getRawHost() ?? ''),
            'port' => $parsed->getPort(),
            'path' => $parsed->getRawPath(),
            'query' => $parsed->getRawQuery() ?? '',
            'fragment' => $parsed->getRawFragment() ?? '',
        ];
    }

    public static function isHost(string $host): bool
    {
        $parsed = Rfc3986Uri::parse('//' . $host);

        return (
            $parsed !== null
            && $parsed->getRawUserInfo() === null
            && $parsed->getPort() === null
            && strtolower($parsed->getRawHost() ?? '') === strtolower($host)
        );
    }
}
