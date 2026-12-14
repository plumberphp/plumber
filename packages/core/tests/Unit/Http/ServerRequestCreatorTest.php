<?php

declare(strict_types=1);

use Plumber\Http\Message\UploadedFile;
use Plumber\Http\ServerRequestCreator;
use Plumber\Tests\Support\Cgi;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves a POST under php-cgi, the way a web server hands over a request body: on stdin, announced by CONTENT_LENGTH.
 *
 * @return array{list<string>, string} the response headers and what Support/serve.php printed
 */
function plumberServeUnderCgi(string $body): array
{
    $script = dirname(__DIR__, 2) . '/Support/serve.php';

    return Cgi::run($script, [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/',
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string) strlen($body),
        // php-cgi runs the script of the environment, not the one of its arguments, once there is a request.
        'SCRIPT_FILENAME' => $script,
        'REDIRECT_STATUS' => '200',
    ], $body);
}

beforeEach(function (): void {
    $this->saved = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
    $_GET = $_POST = $_COOKIE = $_FILES = [];
    $_SERVER = [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/',
        'HTTP_HOST' => 'example.test',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
    ];
    $this->make = fn(): ServerRequestInterface => (new ServerRequestCreator())->fromGlobals();
});

afterEach(function (): void {
    [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $this->saved;
});

describe('ServerRequestCreator basics', function (): void {
    it('builds a PSR-7 server request from the superglobals', function (): void {
        $_SERVER['REQUEST_URI'] = '/users/7?page=2';
        $_GET = ['page' => '2'];
        $_COOKIE = ['sid' => 'abc'];
        $r = ($this->make)();

        expect($r)->toBeInstanceOf(ServerRequestInterface::class)
            ->and($r->getMethod())->toBe('GET')
            ->and((string) $r->getUri())->toBe('http://example.test/users/7?page=2')
            ->and($r->getRequestTarget())->toBe('/users/7?page=2')
            ->and($r->getQueryParams())->toBe(['page' => '2'])
            ->and($r->getCookieParams())->toBe(['sid' => 'abc'])
            ->and($r->getServerParams())->toBe($_SERVER)
            ->and($r->getProtocolVersion())->toBe('1.1')
            ->and($r->getParsedBody())->toBeNull()
            ->and($r->getUploadedFiles())->toBe([])
            ->and((string) $r->getBody())->toBe('');
    });

    it('reads the body of the request from php://input', function (string $body): void {
        [, $content] = plumberServeUnderCgi($body);

        expect($content)->toBe("POST\n{$body}");
    })->with([
        'JSON' => ['{"name":"plumber"}'],
        'longer than one read' => [str_repeat('0123456789', 3_000)],
    ]);

    it('defaults the method to GET', function (): void {
        unset($_SERVER['REQUEST_METHOD']);

        expect(($this->make)()->getMethod())->toBe('GET');
    });

    it('keeps valid method tokens', function (string $method): void {
        $_SERVER['REQUEST_METHOD'] = $method;

        expect(($this->make)()->getMethod())->toBe($method);
    })->with(['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD', 'PURGE']);

    it('replaces an invalid method by UNKNOWN instead of throwing', function (mixed $method): void {
        $_SERVER['REQUEST_METHOD'] = $method;

        expect(($this->make)()->getMethod())->toBe('UNKNOWN');
    })->with([[''], ['GE T'], ["GET\r\nX: y"], [['GET']], [5]]);
});

describe('ServerRequestCreator protocol', function (): void {
    it('parses SERVER_PROTOCOL', function (mixed $protocol, string $expected): void {
        $_SERVER['SERVER_PROTOCOL'] = $protocol;

        expect(($this->make)()->getProtocolVersion())->toBe($expected);
    })->with([
        ['HTTP/1.0', '1.0'],
        ['HTTP/1.1', '1.1'],
        ['HTTP/2', '2'],
        ['HTTP/2.0', '2.0'],
        ['HTTP/3', '3'],
        ['SPDY/3', '1.1'],
        ['HTTP/1.11', '1.1'],
        ['HTTP/', '1.1'],
        ['', '1.1'],
        ["HTTP/1.1\n", '1.1'],
        [['x'], '1.1'],
        [null, '1.1'],
    ]);

    it('defaults to 1.1 when SERVER_PROTOCOL is missing', function (): void {
        unset($_SERVER['SERVER_PROTOCOL']);

        expect(($this->make)()->getProtocolVersion())->toBe('1.1');
    });
});

describe('ServerRequestCreator headers', function (): void {
    it('maps HTTP_* variables to headers', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['CONTENT_LENGTH'] = '2';
        $r = ($this->make)();

        expect($r->getHeaderLine('accept'))->toBe('application/json')
            ->and($r->getHeaderLine('X-Forwarded-For'))->toBe('10.0.0.1')
            ->and($r->getHeaderLine('content-type'))->toBe('application/json')
            ->and($r->getHeaderLine('Content-Length'))->toBe('2');
    });

    it('derives Host from the URI, first in the list', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'x';
        $r = ($this->make)();

        expect(array_key_first($r->getHeaders()))->toBe('Host')
            ->and($r->getHeader('Host'))->toBe(['example.test']);
    });

    it('includes a non-default port in Host', function (): void {
        $_SERVER['HTTP_HOST'] = 'example.test:8080';

        expect(($this->make)()->getHeaderLine('Host'))->toBe('example.test:8080');
    });

    it('ignores HTTP_PROXY (httpoxy)', function (): void {
        $_SERVER['HTTP_PROXY'] = 'http://evil.test:8080';
        $r = ($this->make)();

        expect($r->hasHeader('Proxy'))->toBeFalse()
            ->and($r->getHeaders())->not->toHaveKey('Proxy');
    });

    it('does not let HTTP_HOST be injected as a second Host header', function (): void {
        $_SERVER['HTTP_HOST'] = 'example.test';

        expect(($this->make)()->getHeader('Host'))->toBe(['example.test']);
    });

    it('drops headers with CR/LF/NUL/DEL in the value and keeps the rest', function (string $value): void {
        $_SERVER['HTTP_X_BAD'] = $value;
        $_SERVER['HTTP_X_GOOD'] = 'fine';
        $r = ($this->make)();

        expect($r->hasHeader('X-Bad'))->toBeFalse()->and($r->getHeaderLine('X-Good'))->toBe('fine');
    })->with([
        "a\r\nSet-Cookie: x=y",
        "a\nb",
        "a\rb",
        "a\0b",
        "a\x7Fb",
    ]);

    it('does not throw on an HTTP_ key with an empty name', function (): void {
        $_SERVER['HTTP_'] = 'x';

        expect(($this->make)()->getHeaders())->not->toHaveKey('');
    });

    it('trims header values', function (): void {
        $_SERVER['HTTP_X_PAD'] = "  padded \t";

        expect(($this->make)()->getHeaderLine('X-Pad'))->toBe('padded');
    });

    it('survives a numeric header name (regression)', function (): void {
        $_SERVER['HTTP_123'] = 'x';
        $r = ($this->make)();

        expect($r->hasHeader('123'))->toBeTrue()
            ->and($r->getHeader('123'))->toBe(['x'])
            ->and($r->getHeaderLine('123'))->toBe('x')
            ->and($r->getHeaders())->toHaveKey(123)
            ->and($r->getHeaders()[123])->toBe(['x']);
    });

    it('ignores non-string $_SERVER keys and values', function (): void {
        $_SERVER[0] = 'x';
        $_SERVER['HTTP_ARRAY'] = ['a'];
        $_SERVER['HTTP_INT'] = 5;
        $r = ($this->make)();

        expect($r->hasHeader('Array'))->toBeFalse()->and($r->hasHeader('Int'))->toBeFalse();
    });

    it('recovers Authorization from SAPI-specific variables', function (): void {
        $_SERVER['PHP_AUTH_USER'] = 'me';
        $_SERVER['PHP_AUTH_PW'] = 'pw';
        $r = ($this->make)();

        expect($r->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode('me:pw'));
    });

    it('prefers an HTTP_AUTHORIZATION header', function (): void {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc';
        $_SERVER['PHP_AUTH_USER'] = 'me';

        expect(($this->make)()->getHeaderLine('Authorization'))->toBe('Bearer abc');
    });
});

describe('ServerRequestCreator URI handling', function (): void {
    it('detects HTTPS', function (): void {
        $_SERVER['HTTPS'] = 'on';

        expect(($this->make)()->getUri()->getScheme())->toBe('https');

        $_SERVER['HTTPS'] = 'off';
        expect(($this->make)()->getUri()->getScheme())->toBe('http');
    });

    it('falls back to SERVER_NAME for an invalid Host header', function (string $host): void {
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['SERVER_NAME'] = 'real.test';
        $r = ($this->make)();

        expect($r->getUri()->getHost())->toBe('real.test')->and($r->getHeaderLine('Host'))->toBe('real.test');
    })->with(['evil@x', 'a/b', 'a?b']);

    it('falls back to localhost without any usable host', function (): void {
        $_SERVER['HTTP_HOST'] = 'evil@x';

        expect(($this->make)()->getUri()->getHost())->toBe('localhost');
    });

    it('supports an IPv6 host with a port', function (): void {
        $_SERVER['HTTP_HOST'] = '[::1]:8080';
        $r = ($this->make)();

        expect($r->getUri()->getHost())->toBe('[::1]')
            ->and($r->getUri()->getPort())->toBe(8_080)
            ->and($r->getHeaderLine('Host'))->toBe('[::1]:8080');
    });

    it('drops out-of-range ports', function (string $host): void {
        $_SERVER['HTTP_HOST'] = $host;

        expect(($this->make)()->getUri()->getPort())->toBeNull();
    })->with(['example.test:0', 'example.test:65536']);

    it('keeps only path and query of an absolute-form REQUEST_URI', function (): void {
        $_SERVER['REQUEST_URI'] = 'http://evil.test/a?b=1';
        $r = ($this->make)();

        expect($r->getUri()->getHost())->toBe('example.test')
            ->and($r->getUri()->getPath())->toBe('/a')
            ->and($r->getUri()->getQuery())->toBe('b=1')
            ->and($r->getHeaderLine('Host'))->toBe('example.test');
    });

    it('keeps //evil.test/a as a path', function (): void {
        $_SERVER['REQUEST_URI'] = '//evil.test/a';
        $r = ($this->make)();

        expect($r->getUri()->getHost())->toBe('example.test')
            ->and($r->getUri()->getPath())->toBe('//evil.test/a')
            ->and($r->getHeaderLine('Host'))->toBe('example.test');
    });

    it('does not throw on a garbage request target', function (string $target): void {
        $_SERVER['REQUEST_URI'] = $target;

        expect(($this->make)()->getUri()->getHost())->toBe('example.test');
    })->with(['http://a:99999/', "/a\x01b", "/\xFF", 'http://[::1/x']);

    it('works without REQUEST_URI (CLI)', function (): void {
        unset($_SERVER['REQUEST_URI']);
        $_SERVER['SCRIPT_NAME'] = 'bin/app.php';
        $_SERVER['QUERY_STRING'] = 'x=1';

        expect(($this->make)()->getUri()->getQuery())->toBe('x=1');
    });
});

describe('ServerRequestCreator body parsing', function (): void {
    it('parses $_POST for form POSTs', function (string $contentType): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = $contentType;
        $_POST = ['a' => '1'];

        expect(($this->make)()->getParsedBody())->toBe(['a' => '1']);
    })->with([
        'application/x-www-form-urlencoded',
        'application/x-www-form-urlencoded; charset=UTF-8',
        'APPLICATION/X-WWW-FORM-URLENCODED',
        'multipart/form-data; boundary=xyz',
    ]);

    it('gives an empty array for a form POST without fields', function (): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';

        expect(($this->make)()->getParsedBody())->toBe([]);
    });

    it('leaves the parsed body null otherwise', function (string $method, ?string $contentType): void {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = ['a' => '1'];

        if ($contentType !== null) {
            $_SERVER['CONTENT_TYPE'] = $contentType;
        }

        expect(($this->make)()->getParsedBody())->toBeNull();
    })->with([
        'json post' => ['POST', 'application/json'],
        'no content type' => ['POST', null],
        'form but GET' => ['GET', 'application/x-www-form-urlencoded'],
        'form but PUT' => ['PUT', 'application/x-www-form-urlencoded'],
        'lookalike type' => ['POST', 'application/x-www-form-urlencodedx'],
        'prefix elsewhere' => ['POST', 'text/plain; x=multipart/form-data'],
    ]);
});

describe('ServerRequestCreator uploaded files', function (): void {
    it('normalises $_FILES into UploadedFile objects', function (): void {
        $_FILES = [
            'one' => ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/phpA', 'error' => 0, 'size' => 4],
            'many' => [
                'name' => ['x.txt', 'y.txt'],
                'type' => ['text/plain', 'text/plain'],
                'tmp_name' => ['/tmp/phpX', '/tmp/phpY'],
                'error' => [0, 0],
                'size' => [1, 2],
            ],
        ];
        $files = ($this->make)()->getUploadedFiles();

        expect($files['one'])->toBeInstanceOf(UploadedFile::class)
            ->and($files['one']->getClientFilename())->toBe('a.txt')
            ->and($files['one']->getSize())->toBe(4)
            ->and($files['many'][1]->getClientFilename())->toBe('y.txt')
            ->and($files['many'][1]->getSize())->toBe(2);
    });

    it('drops malformed $_FILES without throwing', function (): void {
        $_FILES = ['bad' => 'x', 'worse' => ['tmp_name' => 1]];

        expect(($this->make)()->getUploadedFiles())->toBe([]);
    });

    it('refuses to open forged upload paths', function (): void {
        $_FILES = ['f' => ['name' => 'x', 'type' => 't', 'tmp_name' => '/etc/hosts', 'error' => 0, 'size' => 1]];
        $file = ($this->make)()->getUploadedFiles()['f'];

        expect(fn() => $file->getStream())->toThrow(RuntimeException::class);
    });
});
