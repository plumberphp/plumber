<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * Immutable generic PSR-7 request.
 */
final readonly class Request extends AbstractRequest
{
    /**
     * @param array<array-key, string|list<string>> $headers
     *
     * @throws InvalidArgumentException for an invalid method, URI, header or protocol version
     */
    public function __construct(
        string $method,
        UriInterface|string $uri = '',
        array $headers = [],
        ?StreamInterface $body = null,
        string $protocolVersion = '1.1',
    ) {
        parent::__construct(
            $method,
            $uri instanceof UriInterface ? $uri : new Uri($uri),
            Headers::from($headers),
            $body,
            $protocolVersion,
        );
    }
}
