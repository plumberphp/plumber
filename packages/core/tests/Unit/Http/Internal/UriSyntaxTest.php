<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Internal\StreamIo;
use Plumber\Http\Internal\UriSyntax;

describe('UriSyntax::encode', function (): void {
    it('encodes only what is illegal for the component', function (string $value, string $pattern, string $expected): void {
        expect(UriSyntax::encode($value, $pattern))->toBe($expected);
    })->with([
        'path keeps slash' => ['/a/b', UriSyntax::PATH, '/a/b'],
        'path encodes space' => ['/a b', UriSyntax::PATH, '/a%20b'],
        'path encodes ?' => ['/a?b', UriSyntax::PATH, '/a%3Fb'],
        'path encodes #' => ['/a#b', UriSyntax::PATH, '/a%23b'],
        'path keeps sub-delims' => ["/!\$&'()*+,;=:@", UriSyntax::PATH, "/!\$&'()*+,;=:@"],
        'path keeps valid escape' => ['/a%2fb', UriSyntax::PATH, '/a%2fb'],
        'path fixes stray %' => ['/a%', UriSyntax::PATH, '/a%25'],
        'path fixes %g' => ['/a%g1', UriSyntax::PATH, '/a%25g1'],
        'path encodes unicode' => ['/é', UriSyntax::PATH, '/%C3%A9'],
        'path encodes brackets' => ['/[x]', UriSyntax::PATH, '/%5Bx%5D'],
        'path encodes quote' => ['/"', UriSyntax::PATH, '/%22'],
        'query keeps ? and /' => ['a=b?c/d', UriSyntax::QUERY, 'a=b?c/d'],
        'query encodes #' => ['a#b', UriSyntax::QUERY, 'a%23b'],
        'query encodes space' => ['a b', UriSyntax::QUERY, 'a%20b'],
        'query keeps valid escapes' => ['a=%2F%0A%09%7e', UriSyntax::QUERY, 'a=%2F%0A%09%7e'],
        'query fixes stray %' => ['a=100%', UriSyntax::QUERY, 'a=100%25'],
        'query fixes %zz' => ['a=%zz', UriSyntax::QUERY, 'a=%25zz'],
        'userinfo encodes :' => ['a:b', UriSyntax::USER_INFO, 'a%3Ab'],
        'userinfo encodes @' => ['a@b', UriSyntax::USER_INFO, 'a%40b'],
        'userinfo encodes /' => ['a/b', UriSyntax::USER_INFO, 'a%2Fb'],
        'userinfo keeps valid escapes' => ['a%2F%0A%09%7e', UriSyntax::USER_INFO, 'a%2F%0A%09%7e'],
        'userinfo fixes stray %' => ['a%', UriSyntax::USER_INFO, 'a%25'],
        'userinfo fixes %zz' => ['a%zz', UriSyntax::USER_INFO, 'a%25zz'],
        'empty' => ['', UriSyntax::PATH, ''],
        'idempotent' => ['/a%20b', UriSyntax::PATH, '/a%20b'],
    ]);
});

describe('UriSyntax::encode fast path', function (): void {
    /** The regex path alone: what encode() did before it skipped values that need no encoding. */
    $slow = static fn(string $value, string $illegal): string => (string) preg_replace_callback(
        $illegal,
        static fn(array $match): string => rawurlencode($match[0]),
        $value,
    );

    $components = ['path' => UriSyntax::PATH, 'query' => UriSyntax::QUERY, 'userinfo' => UriSyntax::USER_INFO];

    it('equals the regex path for every byte, alone and in context', function (string $illegal) use ($slow): void {
        for ($byte = 0; $byte < 256; $byte++) {
            foreach ([chr($byte), "/a" . chr($byte), chr($byte) . "b/", "a" . chr($byte) . chr($byte) . "z"] as $value) {
                expect(UriSyntax::encode($value, $illegal))->toBe($slow($value, $illegal), "byte {$byte}");
            }
        }
    })->with($components);

    it('equals the regex path for random strings', function (string $illegal) use ($slow): void {
        mt_srand(20_261_216);
        // Mostly bytes the fast path accepts, so most strings sit on the edge of it; the rest of the byte range and
        // escapes (valid and stray) are in the mix.
        $alphabet = str_split("abcXYZ019-._~!\$&'()*+,;=:@/?%%2F%zz%4");
        $count = count($alphabet) - 1;

        for ($i = 0; $i < 20_000; $i++) {
            $value = '';
            for ($n = mt_rand(0, 24); $n > 0; $n--) {
                $value .= mt_rand(0, 19) === 0 ? chr(mt_rand(0, 255)) : $alphabet[mt_rand(0, $count)];
            }

            expect(UriSyntax::encode($value, $illegal))->toBe($slow($value, $illegal), bin2hex($value));
        }
    })->with($components);

    it('returns a clean value as it is, an escape-free path included', function (): void {
        expect(UriSyntax::encode('/items/42/edit', UriSyntax::PATH))->toBe('/items/42/edit')
            ->and(UriSyntax::encode('a=b&c=d', UriSyntax::QUERY))->toBe('a=b&c=d')
            ->and(UriSyntax::encode('', UriSyntax::USER_INFO))->toBe('');
    });
});

describe('UriSyntax::components', function (): void {
    it('returns empty parts for an empty string', function (): void {
        expect(UriSyntax::components(''))->toBe([
            'scheme' => '',
            'userInfo' => '',
            'host' => '',
            'port' => null,
            'path' => '',
            'query' => '',
            'fragment' => '',
        ]);
    });

    it('lowercases scheme and host and splits the rest', function (): void {
        expect(UriSyntax::components('HTTPS://U:P@HOST.test:8443/a b?q=1 2#f g'))->toBe([
            'scheme' => 'https',
            'userInfo' => 'U:P',
            'host' => 'host.test',
            'port' => 8_443,
            'path' => '/a%20b',
            'query' => 'q=1%202',
            'fragment' => 'f%20g',
        ]);
    });

    it('throws for invalid authorities and ports', function (string $uri): void {
        expect(fn() => UriSyntax::components($uri))->toThrow(InvalidArgumentException::class, 'Unable to parse URI');
    })->with(['http://a:70000/', 'http://a b/', 'http://[::1/', 'http://a:x/']);
});

describe('UriSyntax::isHost', function (): void {
    it('accepts bare hosts', function (string $host): void {
        expect(UriSyntax::isHost($host))->toBeTrue();
    })->with(['example.com', 'EXAMPLE.com', 'localhost', '127.0.0.1', '[::1]', '[2001:db8::1]', 'a-b.test', 'example.com.']);

    it('rejects anything that is not just a host', function (string $host): void {
        expect(UriSyntax::isHost($host))->toBeFalse();
    })->with(['evil@x', 'a/b', 'a?b', 'a#b', 'a:80', 'a b', '[::1', 'a\\b', "a\r\nb"]);
});

describe('StreamIo::attempt', function (): void {
    it('returns the operation result', function (): void {
        expect(StreamIo::attempt(static fn(): string => 'ok', 'msg'))->toBe('ok')
            ->and(StreamIo::attempt(static fn(): int => 0, 'msg'))->toBe(0)
            ->and(StreamIo::attempt(static fn(): string => '', 'msg'))->toBe('');
    });

    it('throws the message for a false result', function (): void {
        expect(fn() => StreamIo::attempt(static fn(): bool => false, 'Nope.'))->toThrow(RuntimeException::class, 'Nope.');
    });

    it('turns warnings into exceptions that carry the PHP message', function (): void {
        expect(fn() => StreamIo::attempt(static fn(): mixed => fopen('/definitely/not/here', FileMode::Read->value), 'Cannot open.'))
            ->toThrow(RuntimeException::class, 'Cannot open. fopen(/definitely/not/here)');
    });

    it('restores the previous error handler, even after an exception', function (): void {
        $seen = [];
        set_error_handler(static function (int $no, string $str) use (&$seen): bool {
            $seen[] = $str;

            return true;
        });

        try {
            try {
                StreamIo::attempt(static fn(): mixed => fopen('/definitely/not/here', FileMode::Read->value), 'x');
            } catch (RuntimeException) {
            }

            trigger_error('after', E_USER_WARNING);
        } finally {
            restore_error_handler();
        }

        expect($seen)->toBe(['after']);
    });

    it('propagates exceptions from the operation', function (): void {
        expect(fn() => StreamIo::attempt(static fn(): never => throw new LogicException('inner'), 'x'))
            ->toThrow(LogicException::class, 'inner');
    });
});
