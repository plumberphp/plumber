<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use JsonException;
use NandorDudas\Plumber\Http\Exception\HttpException;
use Override;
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
final readonly class JsonBodyParser implements MiddlewareInterface
{
    private const int CHUNK_SIZE = 8192;

    /**
     * @param positive-int $maxBytes the largest body decoded
     * @param positive-int $maxDepth the deepest nesting accepted
     */
    public function __construct(
        private int $maxBytes = 1_048_576,
        private int $maxDepth = 64,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        if ($type !== 'application/json' && !str_ends_with($type, '+json')) {
            return $handler->handle($request);
        }

        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $json = $this->read($body);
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
            throw new HttpException(400, 'Malformed or too deeply nested JSON request body.', previous: $e);
        }

        return is_array($data)
            ? $handler->handle($request->withParsedBody($data))
            : throw new HttpException(400, 'The JSON request body must be an object or an array.');
    }

    /**
     * Reads no more than the limit allows, whatever the body claims its size is.
     *
     * @throws HttpException 413 when the body is larger than the limit.
     */
    private function read(StreamInterface $body): string
    {
        $size = $body->getSize();
        if ($size !== null && $size > $this->maxBytes) {
            throw new HttpException(413, 'The request body is too large.');
        }

        $json = '';
        while (!$body->eof() && strlen($json) <= $this->maxBytes) {
            $chunk = $body->read(self::CHUNK_SIZE);
            if ($chunk === '') {
                break;
            }

            $json .= $chunk;
        }

        return strlen($json) > $this->maxBytes ? throw new HttpException(413, 'The request body is too large.') : $json;
    }
}
