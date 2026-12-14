<?php

declare(strict_types=1);

use Plumber\Http\Message\Uri;
use Psr\Http\Message\UriInterface;

describe('Uri parsing', function (): void {
    it('implements PSR-7 and is empty by default', function (): void {
        $u = new Uri();

        expect($u)->toBeInstanceOf(UriInterface::class)
            ->and($u->getScheme())->toBe('')
            ->and($u->getAuthority())->toBe('')
            ->and($u->getUserInfo())->toBe('')
            ->and($u->getHost())->toBe('')
            ->and($u->getPort())->toBeNull()
            ->and($u->getPath())->toBe('')
            ->and($u->getQuery())->toBe('')
            ->and($u->getFragment())->toBe('')
            ->and((string) $u)->toBe('');
    });

    it('splits all components', function (): void {
        $u = new Uri('https://user:pa%20ss@Example.COM:8443/a/b%20c?x=1&y=2#frag');

        expect($u->getScheme())->toBe('https')
            ->and($u->getUserInfo())->toBe('user:pa%20ss')
            ->and($u->getHost())->toBe('example.com')
            ->and($u->getPort())->toBe(8_443)
            ->and($u->getAuthority())->toBe('user:pa%20ss@example.com:8443')
            ->and($u->getPath())->toBe('/a/b%20c')
            ->and($u->getQuery())->toBe('x=1&y=2')
            ->and($u->getFragment())->toBe('frag')
            ->and((string) $u)->toBe('https://user:pa%20ss@example.com:8443/a/b%20c?x=1&y=2#frag');
    });

    it('lowercases the scheme and host but not the path', function (): void {
        $u = new Uri('HTTP://EXAMPLE.com/Path');

        expect($u->getScheme())->toBe('http')->and($u->getHost())->toBe('example.com')->and($u->getPath())->toBe('/Path');
    });

    it('omits default ports and keeps others', function (string $uri, ?int $port): void {
        expect((new Uri($uri))->getPort())->toBe($port);
    })->with([
        ['http://a:80/', null],
        ['https://a:443/', null],
        ['ftp://a:21/', null],
        ['ws://a:80/', null],
        ['wss://a:443/', null],
        ['http://a:443/', 443],
        ['https://a:80/', 80],
        ['http://a:8080/', 8_080],
        ['gopher://a:80/', 80],
        ['//a:80/', 80],
        ['http://a/', null],
    ]);

    it('accepts port 0 and the maximum port', function (): void {
        expect((new Uri('http://a:0/'))->getPort())->toBe(0)
            ->and((new Uri('http://a:65535/'))->getPort())->toBe(65_535);
    });

    it('rejects out-of-range ports', function (): void {
        expect(fn() => new Uri('http://a:65536/'))->toThrow(InvalidArgumentException::class, 'Unable to parse');
    });

    it('parses IPv6 hosts', function (): void {
        $u = new Uri('http://[::1]:8080/x');

        expect($u->getHost())->toBe('[::1]')->and($u->getPort())->toBe(8_080)->and($u->getAuthority())->toBe('[::1]:8080');
    });

    it('handles reference forms', function (string $uri, array $expected): void {
        $u = new Uri($uri);

        expect([$u->getScheme(), $u->getHost(), $u->getPath(), $u->getQuery(), $u->getFragment()])->toBe($expected);
    })->with([
        'relative path' => ['a/b', ['', '', 'a/b', '', '']],
        'rooted path' => ['/a', ['', '', '/a', '', '']],
        'query only' => ['?q=1', ['', '', '', 'q=1', '']],
        'fragment only' => ['#f', ['', '', '', '', 'f']],
        'network-path' => ['//h/p', ['', 'h', '/p', '', '']],
        'mailto' => ['mailto:a@b.c', ['mailto', '', 'a@b.c', '', '']],
        'empty query kept empty' => ['/a?', ['', '', '/a', '', '']],
        'colon in later segment' => ['/a:b', ['', '', '/a:b', '', '']],
        'query with ? and /' => ['/a?b/c?d', ['', '', '/a', 'b/c?d', '']],
        'double slash path' => ['//evil.com/a', ['', 'evil.com', '/a', '', '']],
    ]);

    it('encodes illegal characters without double-encoding', function (string $uri, string $path, string $query, string $fragment): void {
        $u = new Uri($uri);

        expect($u->getPath())->toBe($path)->and($u->getQuery())->toBe($query)->and($u->getFragment())->toBe($fragment);
    })->with([
        'space' => ['/a b', '/a%20b', '', ''],
        'existing escape' => ['/a%20b', '/a%20b', '', ''],
        'stray percent' => ['/100%', '/100%25', '', ''],
        'bad escape' => ['/a%zz', '/a%25zz', '', ''],
        'unicode' => ['/é', '/%C3%A9', '', ''],
        'brackets in query' => ['/?a[]=1', '/', 'a%5B%5D=1', ''],
        'quote in fragment' => ['/#a"b', '/', '', 'a%22b'],
        'space in query' => ['/?a=b c', '/', 'a=b%20c', ''],
    ]);

    it('rejects an unusable host', function (string $uri): void {
        expect(fn() => new Uri($uri))->toThrow(InvalidArgumentException::class);
    })->with([
        'space in host' => ['http://exa mple.com/'],
        'bad port chars' => ['http://a:b/'],
    ]);
});

describe('Uri withers', function (): void {
    it('returns new instances and leaves the original untouched', function (): void {
        $a = new Uri('http://a.test/p?q#f');

        $variants = [
            $a->withScheme('https'),
            $a->withUserInfo('u', 'p'),
            $a->withHost('b.test'),
            $a->withPort(81),
            $a->withPath('/x'),
            $a->withQuery('z=1'),
            $a->withFragment('g'),
        ];

        foreach ($variants as $v) {
            expect($v)->not->toBe($a)->and($v)->toBeInstanceOf(Uri::class);
        }

        expect((string) $a)->toBe('http://a.test/p?q#f');
    });

    it('withScheme normalises and validates', function (): void {
        $u = new Uri('http://a/');

        expect($u->withScheme('HTTPS')->getScheme())->toBe('https')
            ->and($u->withScheme('')->getScheme())->toBe('')
            ->and($u->withScheme('git+ssh')->getScheme())->toBe('git+ssh')
            ->and(fn() => $u->withScheme('1http'))->toThrow(InvalidArgumentException::class, 'Invalid scheme')
            ->and(fn() => $u->withScheme('ht tp'))->toThrow(InvalidArgumentException::class);
    });

    it('withUserInfo encodes and drops the password when the user is empty', function (): void {
        $u = new Uri('http://a/');

        expect($u->withUserInfo('me')->getUserInfo())->toBe('me')
            ->and($u->withUserInfo('me', null)->getUserInfo())->toBe('me')
            ->and($u->withUserInfo('me', '')->getUserInfo())->toBe('me')
            ->and($u->withUserInfo('me', 's3cr:t')->getUserInfo())->toBe('me:s3cr%3At')
            ->and($u->withUserInfo('m e@x', 'p@ss')->getUserInfo())->toBe('m%20e%40x:p%40ss')
            ->and($u->withUserInfo('', 'secret')->getUserInfo())->toBe('')
            ->and($u->withUserInfo('me')->withUserInfo('')->getUserInfo())->toBe('')
            ->and((string) $u->withUserInfo('me', 'pw'))->toBe('http://me:pw@a/');
    });

    it('withHost lowercases, accepts empty and IPv6, and validates', function (): void {
        $u = new Uri('http://a/');

        expect($u->withHost('EXAMPLE.org')->getHost())->toBe('example.org')
            ->and($u->withHost('')->getHost())->toBe('')
            ->and($u->withHost('[::1]')->getHost())->toBe('[::1]')
            ->and($u->withHost('127.0.0.1')->getHost())->toBe('127.0.0.1')
            ->and(fn() => $u->withHost('evil@x'))->toThrow(InvalidArgumentException::class, 'Invalid host')
            ->and(fn() => $u->withHost('a/b'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $u->withHost('a?b'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $u->withHost('a:80'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $u->withHost('a b'))->toThrow(InvalidArgumentException::class);
    });

    it('withPort validates the range', function (): void {
        $u = new Uri('http://a:8080/');

        expect($u->withPort(null)->getPort())->toBeNull()
            ->and($u->withPort(0)->getPort())->toBe(0)
            ->and($u->withPort(65_535)->getPort())->toBe(65_535)
            ->and($u->withPort(80)->getPort())->toBeNull()
            ->and(fn() => $u->withPort(-1))->toThrow(InvalidArgumentException::class, 'Invalid port')
            ->and(fn() => $u->withPort(65_536))->toThrow(InvalidArgumentException::class);
    });

    it('withPath/withQuery/withFragment encode and strip leading delimiters', function (): void {
        $u = new Uri('http://a/');

        expect($u->withPath('/a b')->getPath())->toBe('/a%20b')
            ->and($u->withPath('/a%2Fb')->getPath())->toBe('/a%2Fb')
            ->and($u->withPath('')->getPath())->toBe('')
            ->and($u->withQuery('?a=b c')->getQuery())->toBe('a=b%20c')
            ->and($u->withQuery('')->getQuery())->toBe('')
            ->and($u->withFragment('#sec 1')->getFragment())->toBe('sec%201')
            ->and($u->withFragment('')->getFragment())->toBe('');
    });

    it('withUserInfo/withQuery/withFragment keep valid escapes and fix a stray %', function (): void {
        $u = new Uri('http://a/');

        expect($u->withUserInfo('a%2Fz', 'p%0A')->getUserInfo())->toBe('a%2Fz:p%0A')
            ->and($u->withUserInfo('a%zz', 'p%')->getUserInfo())->toBe('a%25zz:p%25')
            ->and($u->withQuery('a=%2F%0A')->getQuery())->toBe('a=%2F%0A')
            ->and($u->withQuery('a=100%')->getQuery())->toBe('a=100%25')
            ->and($u->withFragment('f%7E')->getFragment())->toBe('f%7E')
            ->and($u->withFragment('f%zz')->getFragment())->toBe('f%25zz');
    });
});

describe('Uri __toString', function (): void {
    it('round-trips common URIs', function (string $uri): void {
        expect((string) new Uri($uri))->toBe($uri);
    })->with([
        ['http://example.com'],
        ['http://example.com/'],
        ['https://example.com:8443/a?b=c#d'],
        ['/relative/path?x=1'],
        ['rel/path'],
        ['?only=query'],
        ['#frag'],
        ['mailto:me@example.com'],
        ['//example.com/p'],
    ]);

    it('drops default ports from the string', function (): void {
        expect((string) new Uri('http://example.com:80/x'))->toBe('http://example.com/x');
    });

    it('prefixes a slash when there is an authority and a rootless path', function (): void {
        $u = (new Uri('http://a'))->withPath('rootless');

        expect((string) $u)->toBe('http://a/rootless');
    });

    it('collapses leading slashes in the path when there is no authority', function (): void {
        $u = (new Uri())->withPath('//evil.com/a');

        expect((string) $u)->toBe('/evil.com/a')
            ->and($u->getPath())->toBe('//evil.com/a');
    });

    it('emits an empty authority for file URIs', function (): void {
        expect((string) new Uri('file:///etc/hosts'))->toBe('file:///etc/hosts');
    });

    it('omits the authority for a scheme without a host', function (): void {
        expect((string) (new Uri())->withScheme('urn')->withPath('isbn:1'))->toBe('urn:isbn:1');
    });

    it('has no authority without a host, even when userinfo and port are set', function (): void {
        $u = (new Uri())->withUserInfo('u')->withPort(8_080);

        expect($u->getAuthority())->toBe('')->and((string) $u)->toBe('');
    });
});

describe('Uri::fromValidParts()', function (): void {
    it('builds the same URI as the withers would', function (): void {
        $parts = Uri::fromValidParts('https', 'api.example.com', 8_443, '/a b/ü', '?q=1 2');
        $withers = new Uri()
            ->withScheme('https')
            ->withHost('api.example.com')
            ->withPort(8_443)
            ->withPath('/a b/ü')
            ->withQuery('?q=1 2');

        expect((string) $parts)->toBe((string) $withers)
            ->and((string) $parts)->toBe('https://api.example.com:8443/a%20b/%C3%BC?q=1%202');
    });

    it('hides the default port of the scheme', function (): void {
        $uri = Uri::fromValidParts('http', 'localhost', 80, '/', '');

        expect($uri->getPort())->toBeNull()->and((string) $uri)->toBe('http://localhost/');
    });
});
