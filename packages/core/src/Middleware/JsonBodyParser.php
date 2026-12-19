<?php

declare(strict_types=1);

namespace Plumber\Middleware;

use JsonException;
use Override;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Internal\InputStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Decodes a JSON request body (`application/json` or `+json`) into the parsed body. Opt-in.
 * A body over the size limit is a 413; malformed JSON, too deep JSON, or JSON that isn't an object or array, a 400.
 * Integers beyond PHP_INT_MAX stay strings rather than losing precision as floats.
 */
// Each limit and each way of reading the body is one branch.
// @mago-expect lint:cyclomatic-complexity
final readonly class JsonBodyParser implements MiddlewareInterface
{
    private const int CHUNK_SIZE = 8_192;

    /**
     * The largest body decoded (128 KiB). PHP array hashing is unseeded, so keys chosen to collide make decoding
     * quadratic in the body size: raise with care.
     */
    private const int DEFAULT_MAX_BYTES = 131_072;

    /**
     * @param positive-int $maxBytes the largest body decoded; defaults to 128 KiB (see self::DEFAULT_MAX_BYTES)
     * @param positive-int $maxDepth json_decode's depth: arrays nested deeper than this are rejected
     */
    public function __construct(
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
        private int $maxDepth = 64,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!array_any($request->getHeader('Content-Type'), self::isJson(...))) {
            return $handler->handle($request);
        }

        $json = $this->body($request);

        if (trim($json) === '') {
            return $handler->handle($request);
        }

        try {
            $data = json_decode(
                $json,
                associative: true,
                depth: $this->maxDepth,
                flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING,
            );
        } catch (JsonException $e) {
            throw new HttpException(
                Status::BadRequest,
                'Malformed or too deeply nested JSON request body.',
                previous: $e,
            );
        }

        if (!is_array($data)) {
            throw new HttpException(Status::BadRequest, 'The JSON request body must be an object or an array.');
        }

        // 1e999 decodes to INF, which no JSON response can carry back.
        array_walk_recursive($data, static function (mixed $value): void {
            if (is_float($value) && !is_finite($value)) {
                throw new HttpException(Status::BadRequest, 'The JSON request body holds a number out of range.');
            }
        });

        return $handler->handle($request->withParsedBody($data));
    }

    /**
     * The Content-Length the client sent, when it is one plain number.
     */
    private static function declared(ServerRequestInterface $request): ?int
    {
        $length = $request->getHeaderLine('Content-Length');

        return preg_match('/^\d{1,18}$/D', $length) === 1 ? (int) $length : null;
    }

    /**
     * One Content-Type value: `application/json` or `+json`, parameters (`; charset=utf-8`) aside. Every value
     * counts, so a request that repeats the header can't slip a JSON body past the parser.
     */
    private static function isJson(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return $type === 'application/json' || str_ends_with($type, '+json');
    }

    /**
     * The raw body: in one read when it is the request's own php://input, else from the start of the stream, which is
     * left rewound for whatever reads it next.
     *
     * @throws HttpException 413 when the body is larger than the limit.
     */
    private function body(ServerRequestInterface $request): string
    {
        $body = $request->getBody();
        $json = $body instanceof InputStream ? $this->readInput($body, $request) : null;
        if ($json !== null) {
            return $json;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $json = $this->read($body, $request);
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $json;
    }

    /**
     * The request's own php://input in one read of at most one byte over the limit; null when the stream was in use
     * already (see InputStream::readUpTo()).
     *
     * @throws HttpException 413 when the body is larger than the limit.
     */
    private function readInput(InputStream $body, ServerRequestInterface $request): ?string
    {
        $declared = self::declared($request);
        if ($declared !== null && $declared > $this->maxBytes) {
            throw new HttpException(Status::ContentTooLarge, 'The request body is too large.');
        }

        $json = $body->readUpTo($this->maxBytes + 1);

        return $json !== null && strlen($json) > $this->maxBytes
            ? throw new HttpException(Status::ContentTooLarge, 'The request body is too large.')
            : $json;
    }

    /**
     * Reads no more than the limit allows, whatever the body claims its size is. A body whose size is known (from
     * the stream, or Content-Length for php://input) is read in one call instead of 8 KiB at a time.
     *
     * @throws HttpException 413 when the body is larger than the limit.
     */
    private function read(StreamInterface $body, ServerRequestInterface $request): string
    {
        // php://input reports no size, or 0, whatever is sent.
        $size = $body->getSize();
        $size = $size !== null && $size > 0 ? $size : self::declared($request);
        if ($size !== null && $size > $this->maxBytes) {
            throw new HttpException(Status::ContentTooLarge, 'The request body is too large.');
        }

        // One byte more than expected: a body longer than it claimed shows at once, and is still bounded below.
        $want = $size !== null && $size > 0 ? $size + 1 : self::CHUNK_SIZE;
        $json = '';
        while (!$body->eof() && strlen($json) <= $this->maxBytes) {
            $chunk = $body->read(min($want, $this->maxBytes + 1 - strlen($json)));
            if ($chunk === '') {
                break;
            }

            $json .= $chunk;
        }

        return strlen($json) > $this->maxBytes
            ? throw new HttpException(Status::ContentTooLarge, 'The request body is too large.')
            : $json;
    }
}
