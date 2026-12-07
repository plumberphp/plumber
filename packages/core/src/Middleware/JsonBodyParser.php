<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use JsonException;
use NandorDudas\Plumber\Http\Exception\HttpException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Decodes a JSON request body (`application/json` or `+json`) into the parsed body. Opt-in.
 * Malformed JSON, or JSON that isn't an object or array, is a 400.
 */
final readonly class JsonBodyParser implements MiddlewareInterface
{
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

        $json = $body->getContents();
        if (trim($json) === '') {
            return $handler->handle($request);
        }

        try {
            $data = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new HttpException(400, 'Malformed JSON request body.', previous: $e);
        }

        return is_array($data)
            ? $handler->handle($request->withParsedBody($data))
            : throw new HttpException(400, 'The JSON request body must be an object or an array.');
    }
}
