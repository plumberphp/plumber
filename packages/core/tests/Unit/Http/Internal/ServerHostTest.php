<?php

declare(strict_types=1);

use Plumber\Http\Internal\ServerHost;
use Plumber\Http\Internal\UriSyntax;

describe('ServerHost::from', function (): void {
    it('picks a well-formed HTTP_HOST', function (array $server, array $expected): void {
        expect(ServerHost::from($server))->toBe($expected);
    })->with([
        'plain' => [['HTTP_HOST' => 'example.com'], ['example.com', null]],
        'with port' => [['HTTP_HOST' => 'example.com:8080'], ['example.com', 8_080]],
        'trailing dot' => [['HTTP_HOST' => 'example.com.'], ['example.com.', null]],
        'ipv4' => [['HTTP_HOST' => '127.0.0.1:3000'], ['127.0.0.1', 3_000]],
        'ipv6' => [['HTTP_HOST' => '[::1]'], ['[::1]', null]],
        'ipv6 with port' => [['HTTP_HOST' => '[::1]:8080'], ['[::1]', 8_080]],
        'ipv6 full' => [['HTTP_HOST' => '[2001:db8::7]:443'], ['[2001:db8::7]', 443]],
        'uppercase kept' => [['HTTP_HOST' => 'EXAMPLE.com'], ['EXAMPLE.com', null]],
        'max port' => [['HTTP_HOST' => 'a.test:65535'], ['a.test', 65_535]],
        'min port' => [['HTTP_HOST' => 'a.test:1'], ['a.test', 1]],
    ]);

    it('drops ports of 0 or above 65535 but keeps the host', function (string $host): void {
        expect(ServerHost::from(['HTTP_HOST' => $host]))->toBe(['a.test', null]);
    })->with(['a.test:0', 'a.test:00', 'a.test:65536', 'a.test:99999']);

    it('brackets a bare IPv6 SERVER_NAME', function (): void {
        expect(ServerHost::from(['SERVER_NAME' => '::1', 'SERVER_PORT' => '8080']))->toBe(['[::1]', 8_080]);
    });

    it('falls back to SERVER_NAME for invalid hosts',function (string $host): void {
        expect(ServerHost::from(['HTTP_HOST' => $host, 'SERVER_NAME' => 'fallback.test']))->toBe(['fallback.test', null]);
    })->with([
        'userinfo' => ['evil@x'],
        'userinfo with creds' => ['user:pw@evil.com'],
        'slash' => ['a/b'],
        'question mark' => ['a?b'],
        'hash' => ['a#b'],
        'space' => ['a b'],
        'empty' => [''],
        'CRLF' => ["a\r\nb"],
        'backslash' => ['a\\b'],
        'six-digit port' => ['a.test:123456'],
        'empty port' => ['a.test:'],
        'alpha port' => ['a.test:http'],
        'unclosed ipv6' => ['[::1'],
        'bad ipv6 chars' => ['[xyz]'],
        'trailing newline' => ["a.test\n"],
        'double port' => ['a:1:2'],
    ]);

    it('falls back to localhost when nothing is usable', function (array $server): void {
        expect(ServerHost::from($server))->toBe(['localhost', null]);
    })->with([
        'empty' => [[]],
        'both invalid' => [['HTTP_HOST' => 'evil@x', 'SERVER_NAME' => 'a/b']],
        'non-string host' => [['HTTP_HOST' => ['a'], 'SERVER_NAME' => 42]],
        'null' => [['HTTP_HOST' => null, 'SERVER_NAME' => null]],
    ]);

    it('uses SERVER_NAME with SERVER_PORT', function (array $server, array $expected): void {
        expect(ServerHost::from($server))->toBe($expected);
    })->with([
        'numeric string port' => [['SERVER_NAME' => 'a.test', 'SERVER_PORT' => '8080'], ['a.test', 8_080]],
        'int port' => [['SERVER_NAME' => 'a.test', 'SERVER_PORT' => 8_080], ['a.test', 8_080]],
        'port in name wins' => [['SERVER_NAME' => 'a.test:81', 'SERVER_PORT' => '8080'], ['a.test', 81]],
        'zero' => [['SERVER_NAME' => 'a.test', 'SERVER_PORT' => '0'], ['a.test', null]],
        'too big' => [['SERVER_NAME' => 'a.test', 'SERVER_PORT' => '70000'], ['a.test', null]],
        'non-numeric' => [['SERVER_NAME' => 'a.test', 'SERVER_PORT' => 'abc'], ['a.test', null]],
        'missing' => [['SERVER_NAME' => 'a.test'], ['a.test', null]],
        'ipv6 name' => [['SERVER_NAME' => '[::1]', 'SERVER_PORT' => '8000'], ['[::1]', 8_000]],
    ]);

    it('ignores SERVER_PORT when HTTP_HOST is used', function (): void {
        expect(ServerHost::from(['HTTP_HOST' => 'a.test', 'SERVER_PORT' => '8080']))->toBe(['a.test', null]);
    });

    it('prefers a valid HTTP_HOST over SERVER_NAME', function (): void {
        expect(ServerHost::from(['HTTP_HOST' => 'a.test', 'SERVER_NAME' => 'b.test']))->toBe(['a.test', null]);
    });

    it('does not use an invalid port from a Host that fell back to SERVER_NAME', function (): void {
        expect(ServerHost::from(['HTTP_HOST' => 'evil@x:99', 'SERVER_NAME' => 'b.test', 'SERVER_PORT' => '81']))
            ->toBe(['b.test', 81]);
    });
});

describe('ServerHost::from, reg-name fast path', function (): void {
    /** The check as it was before the single regex: split with a loose regex, then ask the Uri parser. */
    $reference = static function (string $value): array {
        $loose = '/^(?<host>\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._~%!$&\'()*+,;=-]+)(?::(?<port>[0-9]{1,5}))?$/D';

        if (preg_match($loose, $value, $m) !== 1 || !UriSyntax::isHost($m['host'])) {
            return ['localhost', null];
        }

        $port = ($m['port'] ?? '') !== '' ? (int) $m['port'] : null;

        return [$m['host'], $port !== null && $port >= 1 && $port <= UriSyntax::MAX_PORT ? $port : null];
    };

    it('accepts and rejects exactly what the Uri parser does, for random Host values', function () use ($reference): void {
        mt_srand(20_261_214);
        $alphabet = str_split("abcXYZ019.-_~%!\$&'()*+,;=:[]@/?# \t\r\n\x00\xC3\xA9aAfF");
        $count = count($alphabet) - 1;

        for ($i = 0; $i < 30_000; $i++) {
            $value = '';
            for ($n = mt_rand(0, 12); $n > 0; $n--) {
                $value .= $alphabet[mt_rand(0, $count)];
            }

            expect(ServerHost::from(['HTTP_HOST' => $value]))->toBe($reference($value), json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    });

    it('judges bracketed literals and escapes exactly as the Uri parser does', function () use ($reference): void {
        mt_srand(20_261_215);
        $alphabet = str_split('0123456789abcdefABCDEF:.%[]');
        $count = count($alphabet) - 1;

        for ($i = 0; $i < 20_000; $i++) {
            $body = '';
            for ($n = mt_rand(0, 14); $n > 0; $n--) {
                $body .= $alphabet[mt_rand(0, $count)];
            }
            $value = mt_rand(0, 1) === 1 ? "[{$body}]" . (mt_rand(0, 1) === 1 ? ':8080' : '') : $body;

            expect(ServerHost::from(['HTTP_HOST' => $value]))->toBe($reference($value), $value);
        }
    });

    it('checks every percent escape in a reg-name', function (string $value) use ($reference): void {
        expect(ServerHost::from(['HTTP_HOST' => $value]))->toBe($reference($value));
    })->with(['a%41b', 'a%4', 'a%', '%', '%zz', '%41%', 'a%2fb:81', '%00', '%0a', '%FF']);

    it('keeps every single byte out of the host unless it is a reg-name character', function () use ($reference): void {
        for ($byte = 0; $byte < 256; $byte++) {
            $value = 'a' . chr($byte) . 'b';

            expect(ServerHost::from(['HTTP_HOST' => $value]))->toBe($reference($value), "byte {$byte}");
        }
    });
});
