<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Enum\Status;
use NandorDudas\Plumber\Http\Message\Request;
use NandorDudas\Plumber\Http\Message\Response;
use NandorDudas\Plumber\Http\Message\ServerRequest;
use NandorDudas\Plumber\Http\Message\Stream;
use NandorDudas\Plumber\Http\Message\UploadedFile;
use NandorDudas\Plumber\Http\Message\Uri;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

describe('AbstractMessage (via Response)', function (): void {
    it('defaults to protocol 1.1, no headers and an empty body', function (): void {
        $r = new Response();

        expect($r->getProtocolVersion())->toBe('1.1')
            ->and($r->getHeaders())->toBe([])
            ->and((string) $r->getBody())->toBe('')
            ->and($r->getBody())->toBeInstanceOf(Stream::class);
    });

    it('withProtocolVersion is immutable and validated', function (string $version, bool $valid): void {
        $a = new Response();

        if ($valid) {
            $b = $a->withProtocolVersion($version);
            expect($b->getProtocolVersion())->toBe($version)->and($a->getProtocolVersion())->toBe('1.1')->and($b)->not->toBe($a);
        } else {
            expect(fn() => $a->withProtocolVersion($version))->toThrow(InvalidArgumentException::class, 'protocol version');
        }
    })->with([
        ['1.0', true],
        ['1.1', true],
        ['2', true],
        ['2.0', true],
        ['3', true],
        ['', false],
        ['HTTP/1.1', false],
        ['1.11', false],
        ['1.', false],
        ['x', false],
        ["1.1\n", false],
    ]);

    it('validates the protocol version in constructors', function (): void {
        expect(fn() => new Response(200, protocolVersion: 'bad'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => new Request('GET', '/', protocolVersion: '1.22'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => new ServerRequest('GET', '/', protocolVersion: ''))->toThrow(InvalidArgumentException::class);
    });

    it('headers are case-insensitive and keep the original name', function (): void {
        $r = new Response(200, ['Content-Type' => 'text/plain']);

        expect($r->hasHeader('content-type'))->toBeTrue()
            ->and($r->hasHeader('X-Nope'))->toBeFalse()
            ->and($r->getHeader('CONTENT-TYPE'))->toBe(['text/plain'])
            ->and($r->getHeader('X-Nope'))->toBe([])
            ->and($r->getHeaderLine('content-type'))->toBe('text/plain')
            ->and($r->getHeaderLine('X-Nope'))->toBe('')
            ->and($r->getHeaders())->toBe(['Content-Type' => ['text/plain']]);
    });

    it('withHeader replaces, withAddedHeader appends, withoutHeader removes, all immutably', function (): void {
        $a = new Response(200, ['X-A' => '1']);
        $b = $a->withHeader('x-a', ['2', '3']);
        $c = $b->withAddedHeader('X-A', '4');
        $d = $c->withoutHeader('X-a');

        expect($a->getHeader('X-A'))->toBe(['1'])
            ->and($b->getHeader('X-A'))->toBe(['2', '3'])
            ->and($b->getHeaderLine('X-A'))->toBe('2, 3')
            ->and($c->getHeader('X-A'))->toBe(['2', '3', '4'])
            ->and($d->hasHeader('X-A'))->toBeFalse()
            ->and($c->hasHeader('X-A'))->toBeTrue();
    });

    it('rejects header injection through every setter', function (): void {
        $r = new Response();

        expect(fn() => $r->withHeader('X', "a\r\nSet-Cookie: x=y"))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $r->withAddedHeader('X', "a\0"))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $r->withHeader('X', "a\x7F"))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $r->withHeader("X\r\nY", 'v'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $r->withHeader('', 'v'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => new Response(200, ['Bad Name' => 'v']))->toThrow(InvalidArgumentException::class)
            ->and(fn() => new Response(200, ['X' => "a\nb"]))->toThrow(InvalidArgumentException::class);
    });

    it('supports numeric header names via int keys (regression)', function (): void {
        $r = (new Response())->withHeader('123', 'x');
        $viaCtor = new Response(200, ['123' => 'y']);

        expect($r->getHeaders())->toBe([123 => ['x']])
            ->and($r->hasHeader('123'))->toBeTrue()
            ->and($r->getHeaderLine('123'))->toBe('x')
            ->and($viaCtor->getHeader('123'))->toBe(['y']);
    });

    it('withBody swaps the body immutably', function (): void {
        $a = new Response();
        $body = Stream::fromString('hi');
        $b = $a->withBody($body);

        expect($b->getBody())->toBe($body)->and((string) $a->getBody())->toBe('')->and($b)->not->toBe($a);
    });

    it('shares the mutable body stream between clones', function (): void {
        $body = Stream::fromString('x');
        $a = new Response(200, [], $body);

        expect($a->withHeader('A', 'b')->getBody())->toBe($body);
    });
});

describe('Response', function (): void {
    it('implements PSR-7 with defaults', function (): void {
        $r = new Response();

        expect($r)->toBeInstanceOf(ResponseInterface::class)
            ->and($r->getStatusCode())->toBe(200)
            ->and($r->getReasonPhrase())->toBe('OK');
    });

    it('accepts a Status enum or an int', function (): void {
        expect((new Response(Status::NotFound))->getStatusCode())->toBe(404)
            ->and((new Response(Status::NotFound))->getReasonPhrase())->toBe('Not Found')
            ->and((new Response(201))->getReasonPhrase())->toBe('Created');
    });

    it('uses an empty reason for an unregistered code and a custom one when given', function (): void {
        expect((new Response(299))->getReasonPhrase())->toBe('')
            ->and((new Response(299, reasonPhrase: 'Custom'))->getReasonPhrase())->toBe('Custom')
            ->and((new Response(200, reasonPhrase: 'Fine'))->getReasonPhrase())->toBe('Fine');
    });

    it('rejects statuses outside 100-599', function (int $code): void {
        expect(fn() => new Response($code))->toThrow(InvalidArgumentException::class, 'Invalid HTTP status')
            ->and(fn() => (new Response())->withStatus($code))->toThrow(InvalidArgumentException::class);
    })->with([[99], [0], [600], [1000], [-200]]);

    it('accepts the boundaries 100 and 599', function (): void {
        expect((new Response(100))->getStatusCode())->toBe(100)->and((new Response(599))->getStatusCode())->toBe(599);
    });

    it('rejects reason phrases with control characters', function (string $reason): void {
        expect(fn() => new Response(200, reasonPhrase: $reason))->toThrow(InvalidArgumentException::class, 'reason phrase')
            ->and(fn() => (new Response())->withStatus(200, $reason))->toThrow(InvalidArgumentException::class);
    })->with([
        ["OK\r\nX: y"],
        ["O\nK"],
        ["O\rK"],
        ["O\0K"],
        ["O\x7FK"],
    ]);

    it('accepts tabs and obs-text in a reason phrase', function (): void {
        expect((new Response(200, reasonPhrase: "O\tK\xE9"))->getReasonPhrase())->toBe("O\tK\xE9");
    });

    it('withStatus is immutable and resets the reason', function (): void {
        $a = new Response(200, reasonPhrase: 'Fine');
        $b = $a->withStatus(404);
        $c = $a->withStatus(404, 'Gone Fishing');

        expect($a->getStatusCode())->toBe(200)->and($a->getReasonPhrase())->toBe('Fine')
            ->and($b->getStatusCode())->toBe(404)->and($b->getReasonPhrase())->toBe('Not Found')
            ->and($c->getReasonPhrase())->toBe('Gone Fishing');
    });
});

describe('Request', function (): void {
    it('implements PSR-7 and builds from string or UriInterface', function (): void {
        $a = new Request('GET', 'http://example.com/a?b=1');
        $uri = new Uri('http://other.test/x');
        $b = new Request('POST', $uri);

        expect($a)->toBeInstanceOf(RequestInterface::class)
            ->and($a->getMethod())->toBe('GET')
            ->and((string) $a->getUri())->toBe('http://example.com/a?b=1')
            ->and($b->getUri())->toBe($uri)
            ->and((new Request('GET'))->getUri()->getPath())->toBe('');
    });

    it('puts Host first, derived from the URI with its non-default port', function (): void {
        $r = new Request('GET', 'http://example.com:8080/', ['Accept' => 'x']);

        expect(array_keys($r->getHeaders()))->toBe(['Host', 'Accept'])
            ->and($r->getHeaderLine('Host'))->toBe('example.com:8080')
            ->and($r->getHeaderLine('host'))->toBe('example.com:8080');
    });

    it('omits a default port from Host and adds no Host without a URI host', function (): void {
        expect((new Request('GET', 'http://example.com:80/'))->getHeaderLine('Host'))->toBe('example.com')
            ->and((new Request('GET', '/path'))->hasHeader('Host'))->toBeFalse();
    });

    it('keeps an explicitly given Host header', function (): void {
        $r = new Request('GET', 'http://example.com/', ['host' => 'custom.test']);

        expect($r->getHeader('Host'))->toBe(['custom.test']);
    });

    it('rejects invalid methods', function (string $method): void {
        expect(fn() => new Request($method, '/'))->toThrow(InvalidArgumentException::class, 'Invalid HTTP method')
            ->and(fn() => (new Request('GET', '/'))->withMethod($method))->toThrow(InvalidArgumentException::class);
    })->with([[''], ['GE T'], ["GET\r\n"], ['GET/1.1'], ['G:T']]);

    it('keeps case of custom method tokens and withMethod is immutable', function (): void {
        $a = new Request('get', '/');
        $b = $a->withMethod('PURGE');

        expect($a->getMethod())->toBe('get')->and($b->getMethod())->toBe('PURGE')->and($b)->not->toBe($a);
    });

    it('derives the request target from the URI', function (string $uri, string $target): void {
        expect((new Request('GET', $uri))->getRequestTarget())->toBe($target);
    })->with([
        ['http://a.test', '/'],
        ['http://a.test/', '/'],
        ['', '/'],
        ['/a/b', '/a/b'],
        ['/a?x=1', '/a?x=1'],
        ['?x=1', '/?x=1'],
        ['http://a.test/p?q=1#frag', '/p?q=1'],
    ]);

    it('withRequestTarget overrides, immutably, and validates', function (): void {
        $a = new Request('OPTIONS', 'http://a.test/x');
        $b = $a->withRequestTarget('*');
        $c = $a->withRequestTarget('http://a.test/abs');

        expect($b->getRequestTarget())->toBe('*')
            ->and($c->getRequestTarget())->toBe('http://a.test/abs')
            ->and($a->getRequestTarget())->toBe('/x');

        foreach (["a b", "a\tb", "a\r\nb", "a\0", "a\x7F", ' '] as $bad) {
            expect(fn() => $a->withRequestTarget($bad))->toThrow(InvalidArgumentException::class, 'whitespace');
        }
    });

    it('withUri replaces the Host header and moves it first', function (): void {
        $a = new Request('GET', 'http://a.test/', ['X' => '1']);
        $b = $a->withUri(new Uri('http://b.test:81/y'));

        expect($b->getHeaderLine('Host'))->toBe('b.test:81')
            ->and(array_keys($b->getHeaders()))->toBe(['Host', 'X'])
            ->and((string) $b->getUri())->toBe('http://b.test:81/y')
            ->and($a->getHeaderLine('Host'))->toBe('a.test')
            ->and((string) $a->getUri())->toBe('http://a.test/');
    });

    it('withUri preserveHost keeps an existing Host', function (): void {
        $a = new Request('GET', 'http://a.test/');
        $b = $a->withUri(new Uri('http://b.test/'), preserveHost: true);

        expect($b->getHeaderLine('Host'))->toBe('a.test');
    });

    it('withUri preserveHost sets Host when there is none', function (): void {
        $a = new Request('GET', '/only-path');
        $b = $a->withUri(new Uri('http://b.test/'), preserveHost: true);

        expect($a->hasHeader('Host'))->toBeFalse()->and($b->getHeaderLine('Host'))->toBe('b.test');
    });

    it('withUri without a host leaves Host alone', function (): void {
        $a = new Request('GET', 'http://a.test/');
        $b = $a->withUri(new Uri('/relative'));

        expect($b->getHeaderLine('Host'))->toBe('a.test')->and($b->getUri()->getPath())->toBe('/relative');
    });

    it('withUri keeps a custom request target', function (): void {
        $a = (new Request('GET', 'http://a.test/'))->withRequestTarget('*');

        expect($a->withUri(new Uri('http://b.test/z'))->getRequestTarget())->toBe('*');
    });

    it('withUri replaces an empty Host header value', function (): void {
        $a = new Request('GET', '/p', ['Host' => '']);
        $b = $a->withUri(new Uri('http://b.test/'), preserveHost: true);

        expect($b->getHeaderLine('Host'))->toBe('b.test');
    });

    it('validates constructor headers', function (): void {
        expect(fn() => new Request('GET', '/', ['X' => "a\nb"]))->toThrow(InvalidArgumentException::class);
    });

    it('uses the given body', function (): void {
        $body = Stream::fromString('payload');

        expect((new Request('POST', '/', [], $body))->getBody())->toBe($body);
    });
});

describe('ServerRequest', function (): void {
    it('implements PSR-7 with empty defaults', function (): void {
        $r = new ServerRequest('GET', 'http://a.test/', ['REMOTE_ADDR' => '127.0.0.1']);

        expect($r)->toBeInstanceOf(ServerRequestInterface::class)
            ->and($r->getServerParams())->toBe(['REMOTE_ADDR' => '127.0.0.1'])
            ->and($r->getCookieParams())->toBe([])
            ->and($r->getQueryParams())->toBe([])
            ->and($r->getUploadedFiles())->toBe([])
            ->and($r->getParsedBody())->toBeNull()
            ->and($r->getAttributes())->toBe([])
            ->and($r->getHeaderLine('Host'))->toBe('a.test');
    });

    it('accepts a Uri instance and headers', function (): void {
        $r = new ServerRequest('GET', new Uri('/x'), [], ['X-A' => 'b']);

        expect($r->getHeaderLine('x-a'))->toBe('b')->and($r->getUri()->getPath())->toBe('/x');
    });

    it('with*() return new instances and leave the original untouched', function (): void {
        $a = new ServerRequest('GET', '/');
        $file = new UploadedFile(Stream::fromString('x'));

        $cookies = $a->withCookieParams(['c' => '1']);
        $query = $a->withQueryParams(['q' => '1']);
        $files = $a->withUploadedFiles(['f' => $file]);
        $body = $a->withParsedBody(['b' => 1]);
        $attr = $a->withAttribute('k', 'v');

        expect($cookies->getCookieParams())->toBe(['c' => '1'])
            ->and($query->getQueryParams())->toBe(['q' => '1'])
            ->and($files->getUploadedFiles())->toBe(['f' => $file])
            ->and($body->getParsedBody())->toBe(['b' => 1])
            ->and($attr->getAttributes())->toBe(['k' => 'v'])
            ->and($a->getCookieParams())->toBe([])
            ->and($a->getQueryParams())->toBe([])
            ->and($a->getUploadedFiles())->toBe([])
            ->and($a->getParsedBody())->toBeNull()
            ->and($a->getAttributes())->toBe([]);
    });

    it('accepts arrays, objects and null as a parsed body', function (): void {
        $a = new ServerRequest('POST', '/');
        $o = new stdClass();

        expect($a->withParsedBody($o)->getParsedBody())->toBe($o)
            ->and($a->withParsedBody([])->getParsedBody())->toBe([])
            ->and($a->withParsedBody(['x' => 1])->withParsedBody(null)->getParsedBody())->toBeNull();
    });

    it('rejects scalar parsed bodies', function (mixed $value): void {
        expect(fn() => (new ServerRequest('POST', '/'))->withParsedBody($value))
            ->toThrow(InvalidArgumentException::class, 'parsed body');
    })->with([['str'], [1], [1.5], [true]]);

    it('manages attributes', function (): void {
        $a = (new ServerRequest('GET', '/'))->withAttribute('a', 1)->withAttribute('n', null);
        $b = $a->withoutAttribute('a');

        expect($a->getAttribute('a'))->toBe(1)
            ->and($a->getAttribute('missing'))->toBeNull()
            ->and($a->getAttribute('missing', 'dflt'))->toBe('dflt')
            ->and($a->getAttribute('n', 'dflt'))->toBeNull()
            ->and($b->getAttribute('a', 'gone'))->toBe('gone')
            ->and($b->getAttributes())->toBe(['n' => null])
            ->and($a->getAttributes())->toBe(['a' => 1, 'n' => null])
            ->and($b->withoutAttribute('never-set')->getAttributes())->toBe(['n' => null]);
    });

    it('validates the uploaded files tree', function (): void {
        $a = new ServerRequest('POST', '/');
        $file = new UploadedFile(Stream::fromString());

        expect($a->withUploadedFiles(['a' => ['b' => ['c' => $file]], 'd' => $file])->getUploadedFiles())->toHaveKeys(['a', 'd'])
            ->and($a->withUploadedFiles([])->getUploadedFiles())->toBe([])
            ->and(fn() => $a->withUploadedFiles(['a' => 'string']))->toThrow(InvalidArgumentException::class, 'Uploaded files')
            ->and(fn() => $a->withUploadedFiles(['a' => [$file, null]]))->toThrow(InvalidArgumentException::class)
            ->and(fn() => $a->withUploadedFiles(['a' => new stdClass()]))->toThrow(InvalidArgumentException::class);
    });

    it('inherits request behaviour (method, uri, headers)', function (): void {
        $a = new ServerRequest('GET', 'http://a.test/');
        $b = $a->withMethod('POST')->withUri(new Uri('http://b.test/'))->withHeader('X', 'y')->withAttribute('k', 1);

        expect($b)->toBeInstanceOf(ServerRequest::class)
            ->and($b->getMethod())->toBe('POST')
            ->and($b->getHeaderLine('Host'))->toBe('b.test')
            ->and($b->getHeaderLine('X'))->toBe('y')
            ->and($b->getAttribute('k'))->toBe(1)
            ->and($a->getMethod())->toBe('GET');
    });

    it('rejects an invalid method', function (): void {
        expect(fn() => new ServerRequest('BA D', '/'))->toThrow(InvalidArgumentException::class);
    });
});

describe('ServerRequest headers', function (): void {
    it('takes a Headers object as is, with Host still first', function (): void {
        $request = new ServerRequest('GET', 'https://api.example.com/x', headers: Headers::from(['Accept' => 'a']));

        expect($request->getHeaders())->toBe(['Host' => ['api.example.com'], 'Accept' => ['a']]);
    });
});
