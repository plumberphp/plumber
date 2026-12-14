<?php

declare(strict_types=1);

use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Internal\ServerUri;

beforeEach(function (): void {
    $this->uri = fn(array $server): string => (string) (new ServerUri(new HttpFactory()))->from($server);
});

describe('ServerUri scheme', function (): void {
    it('detects HTTPS', function (mixed $https, string $scheme): void {
        $uri = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => 'a.test', 'HTTPS' => $https, 'REQUEST_URI' => '/']);

        expect($uri->getScheme())->toBe($scheme);
    })->with([
        ['on', 'https'],
        ['ON', 'https'],
        ['1', 'https'],
        ['yes', 'https'],
        ['off', 'http'],
        ['OFF', 'http'],
        ['Off', 'http'],
        ['', 'http'],
        [true, 'http'],
        [1, 'http'],
        [null, 'http'],
    ]);

    it('is http when HTTPS is absent', function (): void {
        expect(($this->uri)(['HTTP_HOST' => 'a.test', 'REQUEST_URI' => '/x']))->toBe('http://a.test/x');
    });

    it('drops the default port for the detected scheme', function (): void {
        expect(($this->uri)(['HTTPS' => 'on', 'HTTP_HOST' => 'a.test:443', 'REQUEST_URI' => '/']))->toBe('https://a.test/')
            ->and(($this->uri)(['HTTP_HOST' => 'a.test:443', 'REQUEST_URI' => '/']))->toBe('http://a.test:443/')
            ->and(($this->uri)(['SERVER_NAME' => 'a.test', 'SERVER_PORT' => '80', 'REQUEST_URI' => '/']))->toBe('http://a.test/')
            ->and(($this->uri)(['HTTPS' => 'on', 'SERVER_NAME' => 'a.test', 'SERVER_PORT' => '8443', 'REQUEST_URI' => '/']))
            ->toBe('https://a.test:8443/');
    });
});

describe('ServerUri host', function (): void {
    it('handles IPv6 hosts', function (): void {
        $uri = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => '[::1]:8080', 'REQUEST_URI' => '/x']);

        expect($uri->getHost())->toBe('[::1]')->and($uri->getPort())->toBe(8_080)->and((string) $uri)->toBe('http://[::1]:8080/x');
    });

    it('drops bad ports and keeps the host', function (string $host): void {
        $uri = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => $host, 'REQUEST_URI' => '/']);

        expect($uri->getHost())->toBe('a.test')->and($uri->getPort())->toBeNull();
    })->with(['a.test:0', 'a.test:65536', 'a.test:70000']);

    it('falls back from an invalid Host to SERVER_NAME and then localhost', function (string $bad): void {
        $withName = (new ServerUri(new HttpFactory()))->from([
            'HTTP_HOST' => $bad,
            'SERVER_NAME' => 'real.test',
            'REQUEST_URI' => '/p',
        ]);
        $without = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => $bad, 'REQUEST_URI' => '/p']);

        expect((string) $withName)->toBe('http://real.test/p')
            ->and((string) $without)->toBe('http://localhost/p');
    })->with(['evil@x', 'a/b', 'a?b', 'a#b', 'a b', "a\r\nb"]);

    it('is localhost for an empty $_SERVER', function (): void {
        expect(($this->uri)([]))->toBe('http://localhost/');
    });
});

describe('ServerUri request target', function (): void {
    it('splits origin-form into path and query', function (string $target, string $path, string $query): void {
        $uri = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => 'a.test', 'REQUEST_URI' => $target]);

        expect($uri->getPath())->toBe($path)->and($uri->getQuery())->toBe($query);
    })->with([
        ['/', '/', ''],
        ['/a/b', '/a/b', ''],
        ['/a/b?x=1&y=2', '/a/b', 'x=1&y=2'],
        ['/a?', '/a', ''],
        ['/a?x=1?y=2', '/a', 'x=1?y=2'],
        ['/a#frag', '/a', ''],
        ['/a?x=1#frag', '/a', 'x=1'],
        ['/a b', '/a%20b', ''],
        ['/a?x=b c', '/a', 'x=b%20c'],
        ['/a%20b', '/a%20b', ''],
        ['/100%', '/100%25', ''],
        ['/é', '/%C3%A9', ''],
        ['*', '*', ''],
        ['?only=query', '/', 'only=query'],
    ]);

    it('keeps only path and query of an absolute-form target', function (): void {
        $server = ['HTTP_HOST' => 'real.test', 'REQUEST_URI' => 'http://evil.com:81/a/b?x=1#f'];
        $uri = (new ServerUri(new HttpFactory()))->from($server);

        expect($uri->getHost())->toBe('real.test')
            ->and($uri->getPort())->toBeNull()
            ->and($uri->getPath())->toBe('/a/b')
            ->and($uri->getQuery())->toBe('x=1')
            ->and($uri->getFragment())->toBe('')
            ->and((string) $uri)->toBe('http://real.test/a/b?x=1');
    });

    it('uses / for an absolute-form target without a path', function (): void {
        expect(($this->uri)(['HTTP_HOST' => 'real.test', 'REQUEST_URI' => 'http://evil.com']))->toBe('http://real.test/')
            ->and(($this->uri)(['HTTP_HOST' => 'real.test', 'REQUEST_URI' => 'https://evil.com?x=1']))->toBe('http://real.test/?x=1');
    });

    it('uses / for an unparsable absolute-form target', function (): void {
        expect(($this->uri)(['HTTP_HOST' => 'real.test', 'REQUEST_URI' => 'http://a:99999/p?q']))->toBe('http://real.test/');
    });

    it('keeps //evil.com/a as a path', function (): void {
        $uri = (new ServerUri(new HttpFactory()))->from(['HTTP_HOST' => 'real.test', 'REQUEST_URI' => '//evil.com/a?b=1']);

        expect($uri->getHost())->toBe('real.test')
            ->and($uri->getPath())->toBe('//evil.com/a')
            ->and($uri->getQuery())->toBe('b=1')
            ->and((string) $uri)->toBe('http://real.test//evil.com/a?b=1');
    });

    it('falls back to PATH_INFO and QUERY_STRING when REQUEST_URI is missing or empty', function (mixed $requestUri): void {
        $server = ['HTTP_HOST' => 'a.test', 'PATH_INFO' => '/users', 'SCRIPT_NAME' => '/index.php', 'QUERY_STRING' => 'x=1'];

        if ($requestUri !== null) {
            $server['REQUEST_URI'] = $requestUri;
        }

        expect(($this->uri)($server))->toBe('http://a.test/users?x=1');
    })->with([[null], [''], [42]]);

    it('falls back to / when nothing else is known', function (): void {
        expect(($this->uri)(['HTTP_HOST' => 'a.test', 'SCRIPT_NAME' => '/index.php', 'PATH_INFO' => 5, 'QUERY_STRING' => ['x']]))->toBe('http://a.test/');
    });
});

describe('ServerUri origin-form target split', function (): void {
    it('splits path and query where the regex split did', function (): void {
        mt_srand(20_261_218);
        $alphabet = str_split("/ab?#=&%\n\r 1é*");
        $count = count($alphabet) - 1;
        $uri = new ServerUri(new HttpFactory());

        for ($i = 0; $i < 20_000; $i++) {
            $target = '/';
            for ($n = mt_rand(0, 12); $n > 0; $n--) {
                $target .= $alphabet[mt_rand(0, $count)];
            }

            preg_match('/^([^?#]*)(?:\?([^#]*))?/', $target, $m);
            $got = $uri->from(['HTTP_HOST' => 'a.test', 'REQUEST_URI' => $target]);

            expect([$got->getPath(), $got->getQuery()])->toBe([
                \Plumber\Http\Internal\UriSyntax::encode($m[1], \Plumber\Http\Internal\UriSyntax::PATH),
                \Plumber\Http\Internal\UriSyntax::encode(ltrim($m[2] ?? '', '?'), \Plumber\Http\Internal\UriSyntax::QUERY),
            ], bin2hex($target));
        }
    });
});
