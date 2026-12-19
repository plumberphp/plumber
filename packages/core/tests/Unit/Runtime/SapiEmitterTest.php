<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\SapiEmitter;
use Plumber\Tests\Support\Cgi;
use Plumber\Tests\Support\TestStream;
use Psr\Http\Message\ResponseInterface;

function plumberEmitted(ResponseInterface $response, ?SapiEmitter $emitter = null): string
{
    ob_start();

    try {
        ($emitter ?? new SapiEmitter())->emit($response);
    } finally {
        $output = (string) ob_get_clean();
    }

    return $output;
}

function plumberResponse(int $status = 200, string $body = ''): ResponseInterface
{
    $factory = new HttpFactory();

    return $factory->createResponse($status)->withBody($factory->createStream($body));
}

/**
 * Runs the emitter under php-cgi (a real SAPI, where header() works) and returns [headers, body].
 *
 * @param array<string, list<string>> $headers
 *
 * @return array{list<string>, string}
 */
function plumberEmitUnderCgi(int $status, array $headers = [], string $body = '', array $extra = []): array
{
    $spec = ['status' => $status, 'headers' => $headers, 'body' => $body] + $extra;

    return Cgi::run(dirname(__DIR__, 2) . '/Support/emit.php', ['EMIT_SPEC' => json_encode($spec)]);
}

describe('SapiEmitter body', function (): void {
    it('throws before sending anything when the body is not readable', function (string $kind): void {
        $factory = new HttpFactory();
        $body = $kind === 'write-only'
            ? $factory->createStreamFromFile(PhpStream::Output->value, FileMode::WriteTruncate)
            : $factory->createStream('hello');
        match ($kind) {
            'closed' => $body->close(),
            'detached' => $body->detach(),
            default => null,
        };
        $response = $factory->createResponse(200)->withHeader('Set-Cookie', 'sid=abc')->withBody($body);

        expect(fn() => plumberEmitted($response))->toThrow(RuntimeException::class, 'not readable');
    })->with(['write-only', 'closed', 'detached']);

    it('does not read the body of a bodiless response', function (): void {
        $factory = new HttpFactory();
        $body = $factory->createStreamFromFile(PhpStream::Output->value, FileMode::WriteTruncate);

        expect(plumberEmitted($factory->createResponse(204)->withBody($body)))->toBe('');
    });

    it('echoes the body', function (): void {
        expect(plumberEmitted(plumberResponse(200, 'hello world')))->toBe('hello world');
    });

    it('emits nothing for an empty body', function (): void {
        expect(plumberEmitted(plumberResponse(200, '')))->toBe('');
    });

    it('emits a body larger than one chunk in full', function (): void {
        $body = str_repeat('abcdefghij', 3_000);

        expect(plumberEmitted(plumberResponse(200, $body)))->toBe($body);
    });

    it('reads in chunks of the configured size', function (): void {
        $stream = new TestStream('0123456789', seekable: false);
        $response = plumberResponse()->withBody($stream);

        expect(plumberEmitted($response, new SapiEmitter(chunkSize: 4)))->toBe('0123456789')
            ->and($stream->reads)->toBe([4, 4, 4]);
    });

    it('reads a body of unknown size in chunks of 8 KiB by default', function (): void {
        $stream = new TestStream(str_repeat('a', 8_193), seekable: false, sizeKnown: false);

        expect(plumberEmitted(plumberResponse()->withBody($stream)))->toBe(str_repeat('a', 8_193))
            ->and($stream->reads)->toBe([8_192, 8_192]);
    });

    it('writes a body of known size up to 1 MiB at once, and a larger one in chunks', function (): void {
        $small = new TestStream(str_repeat('a', 100_000), seekable: false);
        $large = new TestStream(str_repeat('b', 1_048_577), seekable: false);

        expect(plumberEmitted(plumberResponse()->withBody($small)))->toBe(str_repeat('a', 100_000))
            ->and($small->reads)->toBe([100_000])
            ->and(plumberEmitted(plumberResponse()->withBody($large)))->toBe(str_repeat('b', 1_048_577))
            ->and($large->reads[0])->toBe(8_192);
    });

    it('accepts a chunk size of one byte', function (): void {
        $stream = new TestStream('abc', seekable: false);

        expect(plumberEmitted(plumberResponse()->withBody($stream), new SapiEmitter(1)))->toBe('abc')
            ->and($stream->reads)->toBe([1, 1, 1]);
    });

    it('refuses a chunk size that could not read the body', function (int $chunkSize): void {
        new SapiEmitter($chunkSize);
    })->with([0, -1])->throws(InvalidArgumentException::class, 'The chunk size must be at least 1 byte');

    it('rewinds a seekable body that was already read', function (): void {
        $response = plumberResponse(200, 'again');
        $response->getBody()->getContents();

        expect(plumberEmitted($response))->toBe('again');
    });

    it('emits a body that cannot seek', function (): void {
        $response = plumberResponse()->withBody(new TestStream('streamed', seekable: false, sizeKnown: false));

        expect(plumberEmitted($response))->toBe('streamed');
    });

    it('stops when a stream yields an empty chunk before its end', function (): void {
        $response = plumberResponse()->withBody(new TestStream('', seekable: false, neverEof: true));

        expect(plumberEmitted($response))->toBe('');
    });

    it('emits no body for bodiless statuses', function (int $status): void {
        expect(plumberEmitted(plumberResponse($status, 'must not appear')))->toBe('');
    })->with([100, 101, 199, 204, 205, 304]);

    it('emits a body for other statuses', function (int $status): void {
        expect(plumberEmitted(plumberResponse($status, 'body')))->toBe('body');
    })->with([200, 201, 202, 206, 301, 400, 404, 500, 503]);

    it('does not touch the body of a bodiless response', function (): void {
        $stream = new TestStream('x');
        plumberEmitted(plumberResponse(204)->withBody($stream));

        expect($stream->reads)->toBe([]);
    });
});

describe('SapiEmitter headers already sent', function (): void {
    it('throws a RuntimeException naming where the output started', function (): void {
        $script = <<<'PHP'
            require $argv[1];
            echo 'early output';
            try {
                (new Plumber\Runtime\SapiEmitter())->emit(
                    (new Plumber\Http\Factory\HttpFactory())->createResponse(200),
                );
            } catch (RuntimeException $e) {
                echo "\nCAUGHT: " . $e->getMessage();
            }
            PHP;

        $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
        $process = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-r', $script, $autoload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        expect($out)->toStartWith('early output')
            ->and($out)->toMatch('/CAUGHT: Headers were already sent in .*:\d+\./');
    });
});

describe('SapiEmitter headers (under php-cgi)', function (): void {
    it('sends the status line, headers and body', function (): void {
        [$headers, $body] = plumberEmitUnderCgi(
            201,
            ['Content-Type' => ['application/json'], 'X-Custom' => ['a']],
            '{"ok":true}',
        );

        expect($headers)->toContain('Status: 201 Created')
            ->and($headers)->toContain('Content-Type: application/json')
            ->and($headers)->toContain('X-Custom: a')
            ->and($body)->toBe('{"ok":true}');
    });

    it('sends every Set-Cookie as its own header line', function (): void {
        [$headers] = plumberEmitUnderCgi(200, ['Set-Cookie' => ['a=1; Path=/', 'b=2; HttpOnly']]);

        expect($headers)->toContain('Set-Cookie: a=1; Path=/')
            ->and($headers)->toContain('Set-Cookie: b=2; HttpOnly');
    });

    it('adds Set-Cookie lines to the ones already set, never replacing them', function (): void {
        [$headers] = plumberEmitUnderCgi(
            200,
            ['Set-Cookie' => ['a=1', 'b=2']],
            extra: ['preset' => ['Set-Cookie: pre=1']],
        );

        expect(array_values(array_filter($headers, static fn(string $line): bool => str_starts_with($line, 'Set-Cookie'))))
            ->toBe(['Set-Cookie: pre=1', 'Set-Cookie: a=1', 'Set-Cookie: b=2']);
    });

    it('emits a header whose name is all digits', function (): void {
        [$headers] = plumberEmitUnderCgi(200, ['123' => ['x']]);

        expect($headers)->toContain('123: x');
    });

    it('sends repeated values of other headers as separate lines', function (): void {
        [$headers] = plumberEmitUnderCgi(200, ['Vary' => ['Accept', 'Origin']]);

        expect($headers)->toContain('Vary: Accept')->and($headers)->toContain('Vary: Origin');
    });

    it('lets the first value of a header replace one already set, the next ones adding', function (): void {
        [$headers] = plumberEmitUnderCgi(
            200,
            ['X-Thing' => ['mine', 'more']],
            extra: ['preset' => ['X-Thing: preset', 'X-Other: kept']],
        );

        expect(array_values(array_filter($headers, static fn(string $line): bool => str_starts_with($line, 'X-Thing'))))
            ->toBe(['X-Thing: mine', 'X-Thing: more'])
            ->and($headers)->toContain('X-Other: kept');
    });

    it('drops Transfer-Encoding, the server frames the message', function (): void {
        [$headers, $body] = plumberEmitUnderCgi(
            200,
            ['Transfer-Encoding' => ['chunked'], 'transfer-encoding' => ['gzip'], 'X-Keep' => ['1']],
            'x',
        );

        // The anchors tell a response that was emitted from a child that produced nothing.
        expect(implode("\n", $headers))->not->toContain('Transfer-Encoding')
            ->and($headers)->toContain('X-Keep: 1')
            ->and($body)->toBe('x');
    });

    it('drops Content-Length from responses that must not have a body', function (int $status): void {
        [$headers, $body] = plumberEmitUnderCgi($status, ['Content-Length' => ['5'], 'X-Keep' => ['1']], 'hello');

        expect(implode("\n", $headers))->not->toContain('Content-Length')
            ->and($headers)->toContain('X-Keep: 1')
            ->and($body)->toBe('');
    })->with([100, 204, 205]);

    it('keeps the Content-Length of a 304', function (): void {
        [$headers, $body] = plumberEmitUnderCgi(304, ['Content-Length' => ['5']], 'hello');

        expect($headers)->toContain('Content-Length: 5')->and($body)->toBe('');
    });

    it('keeps Content-Length on a normal response', function (): void {
        [$headers] = plumberEmitUnderCgi(200, ['Content-Length' => ['5']], 'hello');

        expect($headers)->toContain('Content-Length: 5');
    });

    it('announces the length of a body it can frame', function (string $body, string $length): void {
        [$headers, $emitted] = plumberEmitUnderCgi(200, ['Content-Type' => ['application/json']], $body);

        expect($headers)->toContain("Content-Length: {$length}")->and($emitted)->toBe($body);
    })->with([
        'small' => ['{"ok":true}', '11'],
        'empty' => ['', '0'],
        'larger than a chunk' => [str_repeat('a', 20_000), '20000'],
    ]);

    it('announces the length of a body that ends within the first chunk, seekable or not', function (array $extra): void {
        [$headers, $body] = plumberEmitUnderCgi(200, [], 'streamed', $extra);

        expect($headers)->toContain('Content-Length: 8')->and($body)->toBe('streamed');
    })->with([
        'body that cannot seek' => [['seekable' => false]],
        'body of unknown size' => [['sizeKnown' => false]],
    ]);

    it('leaves the length to the server when it cannot frame the body', function (array $extra): void {
        [$headers, $body] = plumberEmitUnderCgi(200, ['X-Keep' => ['1']], 'streamed', $extra);

        // The anchor tells a response that was emitted from a child that produced nothing.
        expect(implode("\n", $headers))->not->toContain('Content-Length')
            ->and($headers)->toContain('X-Keep: 1');
    })->with([
        'longer than a chunk, cannot seek' => [['seekable' => false, 'chunk' => 3]],
        'longer than a chunk, unknown size' => [['sizeKnown' => false, 'chunk' => 3]],
        'output handler rewriting the body' => [['handler' => 'ob_gzhandler']],
        'zlib.output_compression' => [['zlib' => true]],
    ]);

    it('keeps a Content-Length the response already has', function (): void {
        [$headers] = plumberEmitUnderCgi(200, ['Content-Length' => ['5']], 'hello');

        expect(array_values(array_filter($headers, static fn(string $line): bool => stripos($line, 'Content-Length') === 0)))
            ->toBe(['Content-Length: 5']);
    });

    it('uses the response reason phrase, falling back to the standard one', function (): void {
        [$headers] = plumberEmitUnderCgi(418, [], '', ['reason' => "I'm a teapot"]);

        expect($headers)->toContain("Status: 418 I'm a teapot");
    });

    it('chunks through the configured size', function (): void {
        [, $body] = plumberEmitUnderCgi(200, [], str_repeat('z', 100), ['chunk' => 7]);

        expect($body)->toBe(str_repeat('z', 100));
    });
});
