<?php

declare(strict_types=1);

namespace Plumber\Http;

use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Internal\InputStream;
use Plumber\Http\Internal\ServerHeaders;
use Plumber\Http\Internal\ServerUri;
use Plumber\Http\Internal\UploadedFiles;
use Plumber\Http\Message\ServerRequest;
use Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\ServerRequestInterface;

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
        $method = $server['REQUEST_METHOD'] ?? Method::Get->value;
        $method = is_string($method) && Headers::isToken($method) ? $method : 'UNKNOWN';

        $uri = new ServerUri($this->factory)->from($server);
        $port = $uri->getPort();

        $request = new ServerRequest(
            $method,
            $uri,
            $server,
            // Host comes from the URI, in front: the request has no header copy to make for it. Invalid header bytes
            // are dropped, never thrown.
            ServerHeaders::from($server, $uri->getHost() . ($port === null ? '' : ':' . $port)),
            new InputStream(), // opened when read: a GET never opens php://input
            $this->protocol($server),
        );

        // Each with*() is a copy of the request: skip the ones that would set what is already there, nothing.
        if ($_COOKIE !== []) {
            $request = $request->withCookieParams($_COOKIE);
        }

        if ($_GET !== []) {
            $request = $request->withQueryParams($_GET);
        }

        if ($_FILES !== []) {
            $request = $request->withUploadedFiles(UploadedFiles::normalize($_FILES));
        }

        // Only a POST has a parsed body to take over: any other method skips the Content-Type lookup and the regex.
        return $method === Method::Post->value
        && preg_match(
            '#^(?:application/x-www-form-urlencoded|multipart/form-data)\b#i',
            $request->getHeaderLine('Content-Type'),
        ) === 1
            ? $request->withParsedBody($_POST)
            : $request;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function protocol(array $server): string
    {
        $protocol = $server['SERVER_PROTOCOL'] ?? '';

        if ($protocol === 'HTTP/1.1') {
            return '1.1'; // nearly every request: no regex for the one value it would yield
        }

        $matches = [];

        return is_string($protocol) && preg_match('#^HTTP/([0-9](?:\.[0-9])?)$#D', $protocol, $matches) === 1
            ? $matches[1]
            : '1.1';
    }
}
