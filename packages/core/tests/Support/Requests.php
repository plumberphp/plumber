<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support;

use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Http\Message\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Requests
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public static function make(
        string $method,
        string $uri,
        array $headers = [],
        ?string $body = null,
    ): ServerRequestInterface {
        $request = new HttpFactory()->createServerRequest($method, $uri);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $body === null ? $request : $request->withBody(Stream::fromString($body));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function json(string $method, string $uri, array $data, string $type = 'application/json'): ServerRequestInterface
    {
        return self::make($method, $uri, ['Content-Type' => $type], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return array<array-key, mixed> */
    public static function decode(ResponseInterface $response): array
    {
        /** @var array<array-key, mixed> */
        return json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
    }
}
