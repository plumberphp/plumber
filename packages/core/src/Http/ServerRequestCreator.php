<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Http\Internal\ServerHeaders;
use NandorDudas\Plumber\Http\Internal\ServerUri;
use NandorDudas\Plumber\Http\Internal\UploadedFiles;
use NandorDudas\Plumber\Http\Message\ServerRequest;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

use function is_string;
use function preg_match;

/**
 * Builds a ServerRequest from the PHP SAPI superglobals. Client input never makes this throw: whatever cannot be
 * represented (bad Host, odd request URI, invalid header bytes, malformed $_FILES) is repaired or dropped.
 */
final readonly class ServerRequestCreator
{
    public function __construct(
        private HttpFactory $factory = new HttpFactory(),
    ) {}

    public function fromGlobals(): ServerRequestInterface
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        $method = $server['REQUEST_METHOD'] ?? 'GET';
        $method = is_string($method) && Headers::isToken($method) ? $method : 'UNKNOWN';

        $request = $this->factory
            ->createServerRequest($method, new ServerUri($this->factory)->from($server), $server)
            ->withProtocolVersion($this->protocol($server))
            ->withBody($this->body())
            ->withCookieParams($_COOKIE)
            ->withQueryParams($_GET)
            ->withUploadedFiles(UploadedFiles::normalize($_FILES));

        foreach (ServerHeaders::from($server) as $name => $value) {
            try {
                // A numeric name ("123: x") is an int array key by now.
                $request = $request->withHeader((string) $name, $value);
            } catch (InvalidArgumentException) {
                continue; // Header values that are not valid HTTP are dropped.
            }
        }

        $isForm =
            preg_match(
                '#^(?:application/x-www-form-urlencoded|multipart/form-data)\b#i',
                $request->getHeaderLine('Content-Type'),
            ) === 1;

        return $method === 'POST' && $isForm ? $request->withParsedBody($_POST) : $request;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function protocol(array $server): string
    {
        $protocol = $server['SERVER_PROTOCOL'] ?? '';

        $matches = [];

        return is_string($protocol) && preg_match('#^HTTP/([0-9](?:\.[0-9])?)$#D', $protocol, $matches) === 1
            ? $matches[1]
            : '1.1';
    }

    private function body(): StreamInterface
    {
        try {
            return $this->factory->createStreamFromFile('php://input');
        } catch (Throwable) {
            return $this->factory->createStream();
        }
    }
}
