<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;

// The registered code and phrase of every case (IANA HTTP Status Code Registry): a changed number or phrase fails.
$iana = [
    100 => 'Continue',
    101 => 'Switching Protocols',
    103 => 'Early Hints',
    200 => 'OK',
    201 => 'Created',
    202 => 'Accepted',
    203 => 'Non-Authoritative Information',
    204 => 'No Content',
    205 => 'Reset Content',
    206 => 'Partial Content',
    300 => 'Multiple Choices',
    301 => 'Moved Permanently',
    302 => 'Found',
    303 => 'See Other',
    304 => 'Not Modified',
    307 => 'Temporary Redirect',
    308 => 'Permanent Redirect',
    400 => 'Bad Request',
    401 => 'Unauthorized',
    402 => 'Payment Required',
    403 => 'Forbidden',
    404 => 'Not Found',
    405 => 'Method Not Allowed',
    406 => 'Not Acceptable',
    408 => 'Request Timeout',
    409 => 'Conflict',
    410 => 'Gone',
    411 => 'Length Required',
    412 => 'Precondition Failed',
    413 => 'Content Too Large',
    414 => 'URI Too Long',
    415 => 'Unsupported Media Type',
    416 => 'Range Not Satisfiable',
    417 => 'Expectation Failed',
    422 => 'Unprocessable Content',
    428 => 'Precondition Required',
    429 => 'Too Many Requests',
    431 => 'Request Header Fields Too Large',
    500 => 'Internal Server Error',
    501 => 'Not Implemented',
    502 => 'Bad Gateway',
    503 => 'Service Unavailable',
    504 => 'Gateway Timeout',
    505 => 'HTTP Version Not Supported',
];

describe('Status', function () use ($iana): void {
    it('has a non-empty reason phrase for every case', function (Status $status): void {
        expect($status->reasonPhrase())->not->toBe('')
            ->and(Status::from($status->value))->toBe($status)
            ->and($status->value)->toBeGreaterThanOrEqual(100)->toBeLessThan(600);
    })->with(fn() => array_map(static fn(Status $s): array => [$s], Status::cases()));

    it('has distinct reason phrases', function (): void {
        $phrases = array_map(static fn(Status $s): string => $s->reasonPhrase(), Status::cases());

        expect(array_unique($phrases))->toHaveCount(count($phrases));
    });

    it('maps every code to its IANA reason phrase', function (int $code, string $phrase): void {
        expect(Status::from($code)->reasonPhrase())->toBe($phrase);
    })->with(fn() => array_map(null, array_keys($iana), $iana));

    it('has a case for exactly the codes in the table', function () use ($iana): void {
        expect(array_map(static fn(Status $s): int => $s->value, Status::cases()))->toEqualCanonicalizing(array_keys($iana));
    });

    it('does not know unregistered codes', function (): void {
        expect(Status::tryFrom(299))->toBeNull();
    });
});

describe('Method', function (): void {
    it('backs the seven standard methods', function (): void {
        expect(array_map(static fn(Method $m): string => $m->value, Method::cases()))
            ->toBe(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'])
            ->and(Method::from('PATCH'))->toBe(Method::Patch)
            ->and(Method::tryFrom('get'))->toBeNull();
    });
});

describe('HttpException', function (): void {
    it('uses the reason phrase as the default message', function (int $status, string $message): void {
        $e = new HttpException($status);

        expect($e->getMessage())->toBe($message)
            ->and($e->getCode())->toBe($status)
            ->and($e->status)->toBe($status)
            ->and($e->headers)->toBe([])
            ->and($e->getPrevious())->toBeNull();
    })->with([
        [400, 'Bad Request'],
        [401, 'Unauthorized'],
        [402, 'Payment Required'],
        [403, 'Forbidden'],
        [404, 'Not Found'],
        [405, 'Method Not Allowed'],
        [406, 'Not Acceptable'],
        [408, 'Request Timeout'],
        [409, 'Conflict'],
        [410, 'Gone'],
        [413, 'Content Too Large'],
        [415, 'Unsupported Media Type'],
        [422, 'Unprocessable Content'],
        [429, 'Too Many Requests'],
        [500, 'Internal Server Error'],
        [501, 'Not Implemented'],
        [502, 'Bad Gateway'],
        [503, 'Service Unavailable'],
        [504, 'Gateway Timeout'],
        [418, 'Error'],
        [599, 'Error'],
    ]);

    it('keeps an explicit message, headers and previous exception', function (): void {
        $previous = new LogicException('boom');
        $e = new HttpException(405, 'Nope', ['Allow' => 'GET'], $previous);

        expect($e->getMessage())->toBe('Nope')
            ->and($e->headers)->toBe(['Allow' => 'GET'])
            ->and($e->getPrevious())->toBe($previous)
            ->and($e)->toBeInstanceOf(RuntimeException::class);
    });

    it('takes a Status case for its status', function (): void {
        $e = new HttpException(Status::NotFound, headers: ['X-A' => 'b']);

        expect($e->status)->toBe(404)
            ->and($e->getCode())->toBe(404)
            ->and($e->getMessage())->toBe('Not Found')
            ->and($e->headers)->toBe(['X-A' => 'b']);
    });

    it('refuses a status outside 400-599', function (Status|int $status, int $code): void {
        expect(fn() => new HttpException($status))
            ->toThrow(InvalidArgumentException::class, "An HttpException takes a 4xx or 5xx status, got {$code}.");
    })->with([[Status::Ok, 200], [Status::Found, 302], [399, 399], [600, 600], [0, 0]]);
});
