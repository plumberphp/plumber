<?php

declare(strict_types=1);

use Plumber\Http\Exception\HttpException;
use Plumber\Http\Internal\InputStream;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\FakePhpInput;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestStream;
use Psr\Http\Message\ServerRequestInterface;

/** @return array{ServerRequestInterface, CallbackHandler} */
function plumberJsonParse(JsonBodyParser $parser, ServerRequestInterface $request): array
{
    $handler = new CallbackHandler();
    $response = $parser->process($request, $handler);
    expect($response->getStatusCode())->toBe(200);

    return [$handler->last(), $handler];
}

function plumberJsonRequest(string $body, string $type = 'application/json'): ServerRequestInterface
{
    return Requests::make('POST', '/', ['Content-Type' => $type], $body);
}

function plumberExpectHttp(Closure $work, int $status, ?string $message = null): void
{
    expect($work)->toThrow(function (HttpException $e) use ($status, $message): void {
        expect($e->status)->toBe($status);
        if ($message !== null) {
            expect($e->getMessage())->toBe($message);
        }
    });
}

describe('JsonBodyParser', function (): void {
    describe('content type', function (): void {
        it('parses JSON content types', function (string $type): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest('{"a":1}', $type));

            expect($seen->getParsedBody())->toBe(['a' => 1]);
        })->with([
            'plain' => ['application/json'],
            'charset parameter' => ['application/json; charset=utf-8'],
            'upper case' => ['APPLICATION/JSON'],
            'surrounding space' => ['  application/json ; charset=utf-8'],
            '+json suffix' => ['application/vnd.api+json'],
            '+json with parameter' => ['application/ld+json;profile=x'],
        ]);

        it('ignores other content types', function (string $type): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest('{"a":1}', $type));

            expect($seen->getParsedBody())->toBeNull();
        })->with([
            'jsonx' => ['application/jsonx'],
            'text' => ['text/plain'],
            'json prefix only' => ['application/json-seq'],
            'form' => ['application/x-www-form-urlencoded'],
            'empty' => [''],
        ]);

        it('passes a request without Content-Type straight through', function (): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), Requests::make('POST', '/', [], '{"a":1}'));

            expect($seen->getParsedBody())->toBeNull();
        });

        it('does not read the body of a non-JSON request', function (): void {
            $request = plumberJsonRequest('x', 'text/plain')->withBody(
                new TestStream('x', sizeKnown: false, neverEof: true),
            );

            [$seen] = plumberJsonParse(new JsonBodyParser(maxBytes: 1), $request);

            expect($seen->getBody()->tell())->toBe(0);
        });

        it('parses when any of several Content-Type values is JSON', function (): void {
            $request = plumberJsonRequest('{"a":1}', 'application/json')->withAddedHeader('Content-Type', 'text/plain');

            expect($request->getHeader('Content-Type'))->toHaveCount(2);
            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe(['a' => 1]);
        });

        it('parses when the JSON value comes second', function (): void {
            $request = plumberJsonRequest('[1]', 'text/plain')->withAddedHeader('Content-Type', 'application/json');

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe([1]);
        });
    });

    describe('decoding', function (): void {
        it('decodes objects and arrays to arrays', function (string $json, array $expected): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest($json));

            expect($seen->getParsedBody())->toBe($expected);
        })->with([
            'object' => ['{"a":{"b":[1,2]},"c":null}', ['a' => ['b' => [1, 2]], 'c' => null]],
            'list' => ['[1,"two",3.5]', [1, 'two', 3.5]],
            'empty object' => ['{}', []],
            'empty list' => ['[]', []],
            'padded' => ["  \n[1]\n", [1]],
        ]);

        it('keeps integers beyond PHP_INT_MAX as strings', function (): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest('{"id":12345678901234567890}'));

            expect($seen->getParsedBody())->toBe(['id' => '12345678901234567890']);
        });

        it('passes an empty body through unparsed', function (string $body): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest($body));

            expect($seen->getParsedBody())->toBeNull();
        })->with(['empty' => [''], 'whitespace' => [" \n\t "]]);

        it('rewinds a seekable body after reading it', function (): void {
            $request = plumberJsonRequest('{"a":1}');
            $request->getBody()->getContents(); // leaves the pointer at the end

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe(['a' => 1])->and($seen->getBody()->getContents())->toBe('{"a":1}');
        });

        it('handles bodies that cannot seek', function (): void {
            $request = plumberJsonRequest('')->withBody(new TestStream('{"a":1}', seekable: false));

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe(['a' => 1]);
        });

        it('reads a body of declared length in one call, like php://input with a Content-Length', function (): void {
            $json = json_encode(['blob' => str_repeat('x', 20_000)], JSON_THROW_ON_ERROR);
            $stream = new TestStream($json, seekable: false, sizeKnown: false);
            $request = plumberJsonRequest('')->withBody($stream)->withHeader('Content-Length', (string) strlen($json));

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe(['blob' => str_repeat('x', 20_000)])
                ->and($stream->reads)->toBe([strlen($json) + 1]);
        });

        it('reads on past a Content-Length that undersells the body, up to the limit', function (): void {
            $stream = new TestStream('{"a":"0123456789"}', seekable: false, sizeKnown: false);
            $request = plumberJsonRequest('')->withBody($stream)->withHeader('Content-Length', '3');

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBe(['a' => '0123456789']);
            plumberExpectHttp(
                static fn() => new JsonBodyParser(maxBytes: 10)->process(
                    plumberJsonRequest('')->withBody(new TestStream('{"a":"0123456789"}', seekable: false, sizeKnown: false))->withHeader('Content-Length', '3'),
                    new CallbackHandler(),
                ),
                413,
            );
        });

        it('refuses a Content-Length over the limit before reading', function (): void {
            $stream = new TestStream('{}', seekable: false, sizeKnown: false);
            $request = plumberJsonRequest('')->withBody($stream)->withHeader('Content-Length', '999999');

            plumberExpectHttp(static fn() => new JsonBodyParser(maxBytes: 100)->process($request, new CallbackHandler()), 413);
            expect($stream->reads)->toBe([]);
        });

        describe('php://input', function (): void {
            $input = static fn(): ServerRequestInterface => plumberJsonRequest('')->withBody(new InputStream());

            it('decodes the body in a single read, and leaves it readable', function () use ($input): void {
                $json = json_encode(['blob' => str_repeat('x', 100_000)], JSON_THROW_ON_ERROR);

                FakePhpInput::serve($json, function () use ($input, $json): void {
                    [$seen] = plumberJsonParse(new JsonBodyParser(), $input());

                    expect(strlen($seen->getParsedBody()['blob']))->toBe(100_000)
                        ->and(FakePhpInput::$opens)->toBe(1)
                        ->and($seen->getBody()->getContents())->toBe($json);
                });
            });

            it('refuses a body longer than the limit with 413 after one byte too many', function () use ($input): void {
                FakePhpInput::serve('{"a":"0123456789"}', function () use ($input): void {
                    plumberExpectHttp(static fn() => new JsonBodyParser(maxBytes: 10)->process($input(), new CallbackHandler()), 413);
                });
            });

            it('accepts a body of exactly the limit', function () use ($input): void {
                FakePhpInput::serve('{"a":12}', function () use ($input): void {
                    [$seen] = plumberJsonParse(new JsonBodyParser(maxBytes: 8), $input());

                    expect($seen->getParsedBody())->toBe(['a' => 12]);
                });
            });

            it('refuses a Content-Length over the limit without opening the body', function () use ($input): void {
                FakePhpInput::serve('{}', function () use ($input): void {
                    $request = $input()->withHeader('Content-Length', '999999');

                    plumberExpectHttp(static fn() => new JsonBodyParser(maxBytes: 100)->process($request, new CallbackHandler()), 413);
                    expect(FakePhpInput::$opens)->toBe(0);
                });
            });

            it('rejects malformed JSON with 400', function () use ($input): void {
                FakePhpInput::serve('{"a":', function () use ($input): void {
                    plumberExpectHttp(static fn() => new JsonBodyParser()->process($input(), new CallbackHandler()), 400);
                });
            });

            it('rejects a body of "0" with 400 and leaves it readable', function () use ($input): void {
                FakePhpInput::serve('0', function () use ($input): void {
                    $request = $input();

                    plumberExpectHttp(static fn() => new JsonBodyParser()->process($request, new CallbackHandler()), 400);
                    expect($request->getBody()->getContents())->toBe('0');
                });
            });

            it('passes an empty body through', function () use ($input): void {
                [$seen] = plumberJsonParse(new JsonBodyParser(), $input());

                expect($seen->getParsedBody())->toBeNull();
            });

            it('reads a body that was already in use from its start', function () use ($input): void {
                FakePhpInput::serve('{"a":1}', function () use ($input): void {
                    $request = $input();
                    $request->getBody()->getContents();

                    [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

                    expect($seen->getParsedBody())->toBe(['a' => 1]);
                });
            });
        });

        it('reads bodies larger than one chunk', function (): void {
            $big = json_encode(['text' => str_repeat('x', 20_000)]);

            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest($big));

            expect(strlen($seen->getParsedBody()['text']))->toBe(20_000);
        });

        it('stops reading when a stream yields nothing but never ends', function (): void {
            $request = plumberJsonRequest('')->withBody(
                new TestStream('', seekable: false, sizeKnown: false, neverEof: true),
            );

            [$seen] = plumberJsonParse(new JsonBodyParser(), $request);

            expect($seen->getParsedBody())->toBeNull();
        });
    });

    describe('rejections', function (): void {
        it('rejects malformed JSON with 400 and the decoder as cause', function (string $json): void {
            expect(fn() => new JsonBodyParser()->process(plumberJsonRequest($json), new CallbackHandler()))
                ->toThrow(function (HttpException $e): void {
                    expect($e->status)
                        ->toBe(400)
                        ->and($e->getMessage())
                        ->toBe('Malformed or too deeply nested JSON request body.')
                        ->and($e->getPrevious())
                        ->toBeInstanceOf(JsonException::class);
                });
        })->with(['truncated' => ['{"a":'], 'garbage' => ['not json'], 'single quotes' => ["{'a':1}"]]);

        it('rejects JSON deeper than the limit with 400', function (): void {
            $parser = new JsonBodyParser(maxDepth: 2);

            plumberExpectHttp(fn() => $parser->process(plumberJsonRequest('[[1]]'), new CallbackHandler()), 400);
            // within the limit passes
            [$seen] = plumberJsonParse($parser, plumberJsonRequest('[1]'));
            expect($seen->getParsedBody())->toBe([1]);
        });

        it('limits nesting to 63 levels by default (json_decode depth 64)', function (): void {
            $nested = static fn(int $levels): string => str_repeat('[', $levels) . str_repeat(']', $levels);

            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest($nested(63)));
            expect($seen->getParsedBody())->toBeArray();

            plumberExpectHttp(
                fn() => new JsonBodyParser()->process(plumberJsonRequest($nested(64)), new CallbackHandler()),
                400,
                'Malformed or too deeply nested JSON request body.',
            );
        });

        it('rejects JSON that is not an object or array with 400', function (string $json): void {
            plumberExpectHttp(
                fn() => new JsonBodyParser()->process(plumberJsonRequest($json), new CallbackHandler()),
                400,
                'The JSON request body must be an object or an array.',
            );
        })->with(['string' => ['"text"'], 'int' => ['5'], 'float' => ['1.5'], 'true' => ['true'], 'null' => ['null']]);

        it('rejects a number out of range with 400', function (string $json): void {
            plumberExpectHttp(
                fn() => new JsonBodyParser()->process(plumberJsonRequest($json), new CallbackHandler()),
                400,
                'The JSON request body holds a number out of range.',
            );
        })->with([
            'top level' => ['{"n":1e999}'],
            'negative' => ['{"n":-1e999}'],
            'nested' => ['{"a":[{"b":1e999}]}'],
            'in a list' => ['[1e999]'],
        ]);

        it('accepts finite floats', function (): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest('{"n":1e300}'));

            expect($seen->getParsedBody())->toBe(['n' => 1e300]);
        });

        it('rejects a body whose declared size exceeds the limit with 413, without reading it', function (): void {
            $parser = new JsonBodyParser(maxBytes: 10);
            $body = new TestStream('{"a":"0123456789"}');
            $request = plumberJsonRequest('')->withBody($body);

            plumberExpectHttp(
                fn() => $parser->process($request, new CallbackHandler()),
                413,
                'The request body is too large.',
            );
            expect($body->reads)->toBe([]);
        });

        it('accepts a body of exactly the limit', function (): void {
            [$seen] = plumberJsonParse(new JsonBodyParser(maxBytes: 7), plumberJsonRequest('{"a":1}'));

            expect($seen->getParsedBody())->toBe(['a' => 1]);
        });

        it('limits the body to 128 KiB by default', function (): void {
            $fits = '{"a":"' . str_repeat('x', 131_072 - 8) . '"}';

            [$seen] = plumberJsonParse(new JsonBodyParser(), plumberJsonRequest($fits));

            expect($seen->getParsedBody())->toHaveKey('a');
            plumberExpectHttp(
                fn() => new JsonBodyParser()->process(plumberJsonRequest($fits . ' '), new CallbackHandler()),
                413,
                'The request body is too large.',
            );
        });

        it('rejects a body that streams past the limit with 413 whatever size it claims', function (
            bool $neverEof,
        ): void {
            $parser = new JsonBodyParser(maxBytes: 100);
            $body = new TestStream(
                '[' . str_repeat('1,', 5_000) . '1]',
                seekable: false,
                sizeKnown: false,
                neverEof: $neverEof,
            );
            $request = plumberJsonRequest('')->withBody($body);

            plumberExpectHttp(
                fn() => $parser->process($request, new CallbackHandler()),
                413,
                'The request body is too large.',
            );
            // The first chunk is already past the limit: nothing more is read, however long the body goes on.
            expect($body->reads)->toHaveCount(1);
        })->with([false, true]);

        it('does not call the next handler when rejecting', function (): void {
            $handler = new CallbackHandler();

            try {
                new JsonBodyParser()->process(plumberJsonRequest('{'), $handler);
            } catch (HttpException) {
            }

            expect($handler->requests)->toBe([]);
        });
    });
});
