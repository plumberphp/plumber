<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\Status;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Response;
use Plumber\Http\Responder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function Plumber\Result\err;
use function Plumber\Result\ok;

describe('Responder::json', function (): void {
    it('encodes data with the JSON content type', function (): void {
        $r = (new Responder())->json(['a' => 1, 'b' => [true, null]]);

        expect($r->getStatusCode())->toBe(200)
            ->and($r->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and((string) $r->getBody())->toBe('{"a":1,"b":[true,null]}');
    });

    it('uses the readable encoding flags', function (): void {
        $body = (string) (new Responder())->json(['u' => 'a/b é €', 'f' => 1.0])->getBody();

        expect($body)->toBe('{"u":"a/b é €","f":1.0}');
    });

    it('substitutes invalid UTF-8 rather than failing', function (): void {
        $body = (string) (new Responder())->json("bad\xB1byte")->getBody();

        expect($body)->toBe("\"bad\u{FFFD}byte\"");
    });

    it('encodes scalars and null', function (mixed $value, string $json): void {
        expect((string) (new Responder())->json($value)->getBody())->toBe($json);
    })->with([[null, 'null'], [1, '1'], ['s', '"s"'], [[], '[]'], [false, 'false']]);

    it('honours status and extra headers', function (): void {
        $r = (new Responder())->json(['x' => 1], 201, ['X-A' => 'b', 'X-L' => ['1', '2']]);

        expect($r->getStatusCode())->toBe(201)
            ->and($r->getReasonPhrase())->toBe('Created')
            ->and($r->getHeaderLine('X-A'))->toBe('b')
            ->and($r->getHeader('X-L'))->toBe(['1', '2']);
    });

    it('lets caller headers override Content-Type', function (): void {
        $r = (new Responder())->json([], 200, ['content-type' => 'application/problem+json']);

        expect($r->getHeaderLine('Content-Type'))->toBe('application/problem+json');
    });

    it('works with a numeric header name (regression)', function (): void {
        $r = (new Responder())->json(['ok' => true], 200, ['123' => 'x']);

        expect($r->getHeaderLine('123'))->toBe('x')->and($r->getHeaders())->toHaveKey(123);
    });

    it('throws JsonException for unencodable data', function (mixed $value): void {
        expect(fn() => (new Responder())->json($value))->toThrow(JsonException::class);
    })->with([
        'INF' => [INF],
        'NAN' => [NAN],
        'recursive' => [(function (): array {
            $a = [];
            $a['self'] = &$a;

            return $a;
        })()],
    ]);

    it('rejects header injection in extra headers', function (): void {
        expect(fn() => (new Responder())->json([], 200, ['X' => "a\r\nb"]))->toThrow(InvalidArgumentException::class);
    });
});

describe('Responder::text', function (): void {
    it('sets the text content type', function (): void {
        $r = (new Responder())->text('hello', 202, ['X-A' => 'b']);

        expect($r->getStatusCode())->toBe(202)
            ->and($r->getHeaderLine('Content-Type'))->toBe('text/plain; charset=utf-8')
            ->and((string) $r->getBody())->toBe('hello')
            ->and($r->getHeaderLine('X-A'))->toBe('b');
    });

    it('works with a numeric header name (regression)', function (): void {
        $r = (new Responder())->text('x', headers: ['123' => 'x']);

        expect($r->getHeaderLine('123'))->toBe('x');
    });

    it('allows an empty body', function (): void {
        expect((string) (new Responder())->text('')->getBody())->toBe('');
    });
});

describe('Responder::noContent / redirect', function (): void {
    it('noContent is a bare 204', function (): void {
        $r = (new Responder())->noContent();

        expect($r->getStatusCode())->toBe(204)->and($r->getHeaders())->toBe([])->and((string) $r->getBody())->toBe('');
    });

    it('redirect sets Location with 302 by default', function (): void {
        $r = (new Responder())->redirect('/next');

        expect($r->getStatusCode())->toBe(302)->and($r->getHeaderLine('Location'))->toBe('/next');
        expect((new Responder())->redirect('/x', 301)->getStatusCode())->toBe(301);
    });

    it('redirect refuses CR/LF in the location', function (): void {
        expect(fn() => (new Responder())->redirect("/x\r\nSet-Cookie: a=b"))->toThrow(InvalidArgumentException::class);
    });
});

describe('Responder with a Status case', function (): void {
    it('takes a case wherever it takes a status code', function (): void {
        $responder = new Responder();

        expect($responder->json(['x' => 1], Status::Created)->getStatusCode())->toBe(201)
            ->and($responder->text('gone', Status::Gone)->getStatusCode())->toBe(410)
            ->and($responder->redirect('/next', Status::SeeOther)->getStatusCode())->toBe(303);
    });
});

describe('Responder::from', function (): void {
    it('passes responses through untouched', function (): void {
        $response = new Response(418);

        expect((new Responder())->from($response))->toBe($response);
    });

    it('maps null to 204', function (): void {
        expect((new Responder())->from(null)->getStatusCode())->toBe(204);
    });

    it('maps strings and Stringables to text', function (): void {
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'stringy';
            }
        };
        $r = new Responder();

        expect((string) $r->from('plain')->getBody())->toBe('plain')
            ->and($r->from('plain')->getHeaderLine('Content-Type'))->toBe('text/plain; charset=utf-8')
            ->and((string) $r->from($stringable)->getBody())->toBe('stringy')
            ->and($r->from('')->getStatusCode())->toBe(200);
    });

    it('maps arrays and JsonSerializable objects to JSON', function (): void {
        $json = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['j' => 1];
            }
        };
        $r = new Responder();

        expect((string) $r->from(['a' => 1])->getBody())->toBe('{"a":1}')
            ->and($r->from([])->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and((string) $r->from($json)->getBody())->toBe('{"j":1}');
    });

    it('rejects anything else', function (mixed $value, string $type): void {
        expect(fn() => (new Responder())->from($value))->toThrow(LogicException::class, $type);
    })->with([
        'int' => [1, 'int'],
        'float' => [1.5, 'float'],
        'bool' => [true, 'bool'],
        'object' => [new stdClass(), 'stdClass'],
    ]);
});

describe('Responder::from() with a Result', function (): void {
    it('refuses a Result instead of sending its envelope as a 200', function (callable $make): void {
        expect(fn() => (new Responder())->from($make()))->toThrow(
            LogicException::class,
            'Handler returned a Result: map it to a response with ->match(ok: ..., err: ...).',
        );
    })->with([
        'ok' => [fn() => ok(['a' => 1])],
        'err' => [fn() => err(new RuntimeException('internal detail'))],
    ]);
});

describe('Responder::from() error', function (): void {
    it('says what to return instead', function (): void {
        expect(fn() => (new Responder())->from(42))->toThrow(
            LogicException::class,
            'Cannot turn a value of type int into a response: return a ResponseInterface, an array or JsonSerializable'
            . ' (JSON), a string (text) or null (204).',
        );
    });
});

describe('Responder collaborators', function (): void {
    it('uses the injected factories', function (): void {
        $factory = new HttpFactory();
        $responses = new class implements ResponseFactoryInterface {
            /** @var list<int> */
            public array $calls = [];

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                $this->calls[] = $code;

                return new Response($code);
            }
        };
        $streams = new class ($factory) implements StreamFactoryInterface {
            public int $created = 0;

            public function __construct(
                private HttpFactory $inner,
            ) {}

            public function createStream(string $content = ''): Psr\Http\Message\StreamInterface
            {
                ++$this->created;

                return $this->inner->createStream($content);
            }

            public function createStreamFromFile(
                string $filename,
                FileMode|string $mode = FileMode::Read,
            ): Psr\Http\Message\StreamInterface {
                return $this->inner->createStreamFromFile($filename, $mode);
            }

            public function createStreamFromResource($resource): Psr\Http\Message\StreamInterface
            {
                return $this->inner->createStreamFromResource($resource);
            }
        };

        (new Responder($responses, $streams))->text('x', 203);

        expect($responses->calls)->toBe([203])->and($streams->created)->toBe(1);
    });
});
