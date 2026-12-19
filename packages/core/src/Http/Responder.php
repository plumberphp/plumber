<?php

declare(strict_types=1);

namespace Plumber\Http;

use JsonSerializable;
use LogicException;
use Plumber\Http\Enum\Status;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Response;
use Plumber\Http\Message\Stream;
use Plumber\Result\Result;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Stringable;

use function get_debug_type;
use function is_array;
use function json_encode;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Convenience over PSR-17 for the responses an API produces most.
 */
final readonly class Responder
{
    private const int JSON_FLAGS =
        JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private ResponseFactoryInterface $responses = new HttpFactory(),
        private StreamFactoryInterface $streams = new HttpFactory(),
    ) {}

    /**
     * @param array<string, string|list<string>> $headers
     *
     * Invalid UTF-8 becomes U+FFFD rather than failing the response.
     *
     * @throws \JsonException when the data cannot be encoded (INF, NAN, a recursive structure)
     */
    public function json(mixed $data, Status|int $status = Status::Ok, array $headers = []): ResponseInterface
    {
        return $this->respond((string) json_encode($data, self::JSON_FLAGS), 'application/json', $status, $headers);
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function text(string $text, Status|int $status = Status::Ok, array $headers = []): ResponseInterface
    {
        return $this->respond($text, 'text/plain; charset=utf-8', $status, $headers);
    }

    public function noContent(): ResponseInterface
    {
        return $this->responses->createResponse(Status::NoContent->value);
    }

    public function redirect(string $location, Status|int $status = Status::Found): ResponseInterface
    {
        return $this->responses
            ->createResponse($status instanceof Status ? $status->value : $status)
            ->withHeader('Location', $location);
    }

    /**
     * Converts a handler's return value: responses pass through, null is 204, strings are text, arrays and
     * JsonSerializable objects are JSON. A Result is refused: it is JsonSerializable, so sending it would answer 200
     * with its envelope, an Err's payload included. Map it with ->match() first.
     *
     * @throws LogicException for a Result or any other value
     */
    public function from(mixed $value): ResponseInterface
    {
        return match (true) {
            $value instanceof ResponseInterface => $value,
            $value === null => $this->noContent(),
            is_string($value), $value instanceof Stringable => $this->text((string) $value),
            $value instanceof Result => throw new LogicException(
                'Handler returned a Result: map it to a response with ->match(ok: ..., err: ...).',
            ),
            is_array($value), $value instanceof JsonSerializable => $this->json($value),
            default => throw new LogicException(sprintf(
                'Cannot turn a value of type %s into a response: return a ResponseInterface, an array or JsonSerializable'
                . ' (JSON), a string (text) or null (204).',
                get_debug_type($value),
            )),
        };
    }

    /**
     * @param array<array-key, string|list<string>> $headers a numeric header name arrives as an int key
     */
    private function respond(string $body, string $contentType, Status|int $status, array $headers): ResponseInterface
    {
        $status = $status instanceof Status ? $status->value : $status;
        // With the built-in factories, one Response instead of the three createResponse()->with*() would copy.
        $response =
            $this->responses instanceof HttpFactory && $this->streams instanceof HttpFactory
                ? new Response($status, ['Content-Type' => $contentType], Stream::fromString($body))
                : $this->responses
                    ->createResponse($status)
                    ->withHeader('Content-Type', $contentType)
                    ->withBody($this->streams->createStream($body));

        foreach ($headers as $name => $value) {
            $response = $response->withHeader((string) $name, $value);
        }

        return $response;
    }
}
