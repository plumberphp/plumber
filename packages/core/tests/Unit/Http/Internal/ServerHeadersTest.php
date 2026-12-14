<?php

declare(strict_types=1);

use Plumber\Http\Internal\ServerHeaders;

/** @param array<array-key, mixed> $server */
function coreServerHeaderValues(array $server): array
{
    return array_map(static fn(array $values): string => implode(', ', $values), ServerHeaders::from($server)->all());
}

describe('ServerHeaders::from', function (): void {
    it('is empty without headers', function (): void {
        expect(coreServerHeaderValues([]))->toBe([])
            ->and(coreServerHeaderValues(['SERVER_NAME' => 'x', 'REQUEST_METHOD' => 'GET']))->toBe([]);
    });

    it('converts HTTP_* keys to Title-Case names', function (): void {
        expect(coreServerHeaderValues([
            'HTTP_ACCEPT' => 'a',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
            'HTTP_USER_AGENT' => 'ua',
            'HTTP_X_REQUEST_ID' => 'r',
        ]))->toBe([
            'Accept' => 'a',
            'X-Forwarded-For' => '1.2.3.4',
            'User-Agent' => 'ua',
            'X-Request-Id' => 'r',
        ]);
    });

    it('skips Host (derived from the URI) and HTTP_PROXY (httpoxy)', function (): void {
        expect(coreServerHeaderValues(['HTTP_HOST' => 'evil', 'HTTP_PROXY' => 'http://evil:8080', 'HTTP_ACCEPT' => 'x']))
            ->toBe(['Accept' => 'x']);
    });

    it('includes Content-Type and Content-Length only when non-empty', function (): void {
        expect(coreServerHeaderValues(['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '12']))
            ->toBe(['Content-Type' => 'application/json', 'Content-Length' => '12'])
            ->and(coreServerHeaderValues(['CONTENT_TYPE' => '', 'CONTENT_LENGTH' => '']))->toBe([]);
    });

    it('ignores non-string keys and values', function (): void {
        expect(coreServerHeaderValues([0 => 'x', 'HTTP_A' => 1, 'HTTP_B' => ['x'], 'HTTP_C' => null, 'HTTP_D' => 'ok', 5 => 'HTTP_E']))
            ->toBe(['D' => 'ok']);
    });

    it('keeps numeric header names as int keys (regression)', function (): void {
        $headers = coreServerHeaderValues(['HTTP_123' => 'x']);

        expect($headers)->toBe([123 => 'x']);
    });

    it('only treats keys with the exact HTTP_ prefix as headers', function (): void {
        expect(coreServerHeaderValues(['REDIRECT_HTTP_X' => 'a', 'http_lower' => 'b', 'HTTPS' => 'on']))->toBe([]);
    });

    it('picks the headers out of the environment variables around them', function (): void {
        $server = [
            'PATH' => '/usr/bin',
            'CONTENT_MD5' => 'x',
            'CONTENT_TYPE_X' => 'y',
            'HTTP_ACCEPT' => 'application/json',
            'PHP_VERSION' => '8.5',
            'HTTP_X_EMPTY' => '',
            'CONTENT_TYPE' => 'text/plain',
        ];

        expect(coreServerHeaderValues($server))
            ->toBe(['Accept' => 'application/json', 'X-Empty' => '', 'Content-Type' => 'text/plain']);
    });

    it('drops a header that is not valid HTTP instead of throwing', function (): void {
        expect(coreServerHeaderValues([
            'HTTP_GOOD' => 'ok',
            'HTTP_BAD_VALUE' => "a\r\nX-Injected: 1",
            'HTTP_BAD NAME' => 'x',
            'HTTP_' => 'x',
            'HTTP_NUL' => "a\0b",
        ]))->toBe(['Good' => 'ok']);
    });

    it('trims a value and merges names that differ only in the separator', function (): void {
        expect(coreServerHeaderValues(['HTTP_X_A' => ' 1 ', 'HTTP_X-A' => "\t2"]))->toBe(['X-A' => '2']);
    });

    it('puts the given Host first, before an Authorization, and never takes it from HTTP_HOST', function (): void {
        $headers = ServerHeaders::from(['HTTP_HOST' => 'evil', 'HTTP_ACCEPT' => 'x', 'HTTP_AUTHORIZATION' => 't'], 'example.com:8080');

        expect($headers->all())->toBe(['Host' => ['example.com:8080'], 'Authorization' => ['t'], 'Accept' => ['x']])
            ->and(ServerHeaders::from(['HTTP_HOST' => 'evil'])->has('Host'))->toBeFalse();
    });

    describe('Authorization', function (): void {
        it('does not recover credentials when the sent Authorization header is invalid', function (): void {
            expect(coreServerHeaderValues(['HTTP_AUTHORIZATION' => "Bearer a\r\nb", 'PHP_AUTH_USER' => 'u']))->toBe([])
                ->and(coreServerHeaderValues(['HTTP_AUTHORIZATION' => '', 'PHP_AUTH_USER' => 'u']))
                ->toBe(['Authorization' => '']);
        });

        it('drops invalid recovered credentials', function (): void {
            expect(coreServerHeaderValues(['REDIRECT_HTTP_AUTHORIZATION' => "Bearer a\nb"]))->toBe([]);
        });

        it('puts a recovered Authorization before the other headers', function (): void {
            $headers = ServerHeaders::from(['HTTP_ACCEPT' => 'x', 'PHP_AUTH_USER' => 'u'])->all();

            expect(array_key_first($headers))->toBe('Authorization')->and(array_keys($headers))->toBe(['Authorization', 'Accept']);
        });

        it('keeps an existing Authorization header and puts it first', function (): void {
            $headers = coreServerHeaderValues([
                'HTTP_ACCEPT' => 'x',
                'HTTP_AUTHORIZATION' => 'Bearer t',
                'PHP_AUTH_USER' => 'ignored',
            ]);

            expect($headers)->toBe(['Authorization' => 'Bearer t', 'Accept' => 'x'])
                ->and(array_key_first($headers))->toBe('Authorization');
        });

        it('recovers it from REDIRECT_HTTP_AUTHORIZATION', function (): void {
            expect(coreServerHeaderValues(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer r', 'PHP_AUTH_USER' => 'u']))
                ->toBe(['Authorization' => 'Bearer r']);
        });

        it('ignores an empty or non-string REDIRECT_HTTP_AUTHORIZATION', function (): void {
            expect(coreServerHeaderValues(['REDIRECT_HTTP_AUTHORIZATION' => '']))->toBe([])
                ->and(coreServerHeaderValues(['REDIRECT_HTTP_AUTHORIZATION' => 5]))->toBe([]);
        });

        it('builds Basic from PHP_AUTH_USER/PW', function (): void {
            expect(coreServerHeaderValues(['PHP_AUTH_USER' => 'me', 'PHP_AUTH_PW' => 'pw']))
                ->toBe(['Authorization' => 'Basic ' . base64_encode('me:pw')])
                ->and(coreServerHeaderValues(['PHP_AUTH_USER' => 'me']))
                ->toBe(['Authorization' => 'Basic ' . base64_encode('me:')])
                ->and(coreServerHeaderValues(['PHP_AUTH_USER' => 'me', 'PHP_AUTH_PW' => 5]))
                ->toBe(['Authorization' => 'Basic ' . base64_encode('me:')]);
        });

        it('builds Digest from PHP_AUTH_DIGEST', function (): void {
            expect(coreServerHeaderValues(['PHP_AUTH_DIGEST' => 'username="x"']))->toBe(['Authorization' => 'Digest username="x"'])
                ->and(coreServerHeaderValues(['PHP_AUTH_DIGEST' => '']))->toBe([])
                ->and(coreServerHeaderValues(['PHP_AUTH_DIGEST' => 1]))->toBe([]);
        });

        it('prefers redirect over basic over digest', function (): void {
            expect(coreServerHeaderValues(['PHP_AUTH_USER' => 'u', 'PHP_AUTH_DIGEST' => 'd']))
                ->toBe(['Authorization' => 'Basic ' . base64_encode('u:')]);
        });
    });
});

describe('ServerHeaders::from, one pass', function (): void {
    /** The recovery as it was before Host and Authorization got their slots up front: build, then move to the front. */
    $reference = static function (array $server, string $host): array {
        $authorization = static function (array $server): ?string {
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
        };

        $entries = [];
        $authorized = false;

        foreach ($server as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^(?:HTTP_|CONTENT_(?:TYPE|LENGTH)\z)/', $key) !== 1) {
                continue;
            }

            if (!is_string($value) || $key === 'HTTP_HOST' || $key === 'HTTP_PROXY') {
                continue;
            }

            $name = str_starts_with($key, 'HTTP_') ? substr($key, 5) : $key;
            if ($name === $key && $value === '') {
                continue;
            }

            $lower = strtolower(str_replace('_', '-', $name));
            $authorized = $authorized || $lower === 'authorization';
            $value = trim($value, " \t");

            if (Plumber\Http\ValueObject\Headers::isToken($lower) && Plumber\Http\ValueObject\Headers::isValue($value)) {
                $entries[$lower] = [ucwords($lower, '-'), [$value]];
            }
        }

        $recovered = $authorized ? null : $authorization($server);
        $recovered = $recovered === null ? null : trim($recovered, " \t");
        $first = $recovered !== null && Plumber\Http\ValueObject\Headers::isValue($recovered)
            ? ['Authorization', [$recovered]]
            : $entries['authorization'] ?? null;

        if ($first !== null) {
            unset($entries['authorization']);
            $entries = ['authorization' => $first] + $entries;
        }

        if ($host !== '') {
            $entries = ['host' => ['Host', [$host]]] + $entries;
        }

        return Plumber\Http\ValueObject\Headers::fromEntries($entries)->all();
    };

    it('builds the same headers, in the same order, as moving entries to the front did', function () use ($reference): void {
        mt_srand(20_261_217);
        $names = [
            'HTTP_ACCEPT', 'HTTP_HOST', 'HTTP_PROXY', 'HTTP_hOST', 'HTTP_Authorization', 'HTTP_AUTHORIZATION',
            'HTTP_X_A_B', 'HTTP_USER_AGENT', 'CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTP_CONTENT_TYPE', 'HTTP_', 'HTTP_X.Y',
            'HTTP_X Y', 'HTTP_É', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST',
            'PATH', 'SERVER_NAME', 'HTTP_x_lower', 'content_type', 'CONTENT_TYPEX', 'HTTP_0', 7, 42,
        ];
        $values = ['', 'a', ' padded ', "\ttab\t", "bad\r\nvalue", "nul\0", 'Bearer x', 'u', 'd', ['array'], 5, null, 'x y'];

        for ($i = 0; $i < 20_000; $i++) {
            $server = [];
            for ($n = mt_rand(0, 8); $n > 0; $n--) {
                $server[$names[mt_rand(0, count($names) - 1)]] = $values[mt_rand(0, count($values) - 1)];
            }

            foreach (['', 'example.test:8080'] as $host) {
                expect(ServerHeaders::from($server, $host)->all())->toBe($reference($server, $host), json_encode([$server, $host], JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }
    });

    it('keeps the URI host when a lookalike key tries to replace it', function (): void {
        expect(ServerHeaders::from(['HTTP_hOST' => 'evil.test', 'HTTP_ACCEPT' => 'a'], 'good.test')->all())
            ->toBe(['Host' => ['good.test'], 'Accept' => ['a']]);
    });
});
