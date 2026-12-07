<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

use function preg_match;
use function sprintf;

/**
 * Method, request target and URI shared by client and server requests, including the PSR-7 Host header rules.
 */
abstract readonly class AbstractRequest extends AbstractMessage implements RequestInterface
{
    private string $method;

    private UriInterface $uri;

    private ?string $requestTarget;

    /**
     * @throws InvalidArgumentException for an invalid method or protocol version
     */
    public function __construct(
        string $method,
        UriInterface $uri,
        Headers $headers,
        ?StreamInterface $body,
        string $protocolVersion,
    ) {
        $withHost = $uri->getHost() !== '' && !$headers->has('Host');

        parent::__construct(
            $withHost ? $headers->withFirst('Host', self::hostHeader($uri)) : $headers,
            $body,
            $protocolVersion,
        );

        $this->method = self::assertMethod($method);
        $this->uri = $uri;
        $this->requestTarget = null;
    }

    #[\Override]
    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $path = $this->uri->getPath();
        $query = $this->uri->getQuery();

        return ($path === '' ? '/' : $path) . ($query !== '' ? '?' . $query : '');
    }

    /**
     * @throws InvalidArgumentException when the target contains whitespace or a control character
     */
    #[\Override]
    #[\NoDiscard]
    public function withRequestTarget(string $requestTarget): static
    {
        if (preg_match('/[\x00-\x20\x7f]/', $requestTarget) === 1) {
            throw new InvalidArgumentException('A request target cannot contain whitespace or control characters.');
        }

        return clone($this, ['requestTarget' => $requestTarget]);
    }

    #[\Override]
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * @throws InvalidArgumentException for a method that is not an RFC 7230 token
     */
    #[\Override]
    #[\NoDiscard]
    public function withMethod(string $method): static
    {
        return clone($this, ['method' => self::assertMethod($method)]);
    }

    #[\Override]
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    /**
     * Updates the Host header from the URI unless $preserveHost is set and a Host header already exists;
     * the Host header always comes first.
     */
    #[\Override]
    #[\NoDiscard]
    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        $keepHost = $preserveHost && $this->headers->line('Host') !== '';
        $headers = $uri->getHost() === '' || $keepHost
            ? $this->headers
            : $this->headers->withFirst('Host', self::hostHeader($uri));

        return clone($this, ['uri' => $uri, 'headers' => $headers]);
    }

    private static function hostHeader(UriInterface $uri): string
    {
        $port = $uri->getPort();

        return $uri->getHost() . ($port !== null ? ':' . $port : '');
    }

    private static function assertMethod(string $method): string
    {
        return Headers::isToken($method)
            ? $method
            : throw new InvalidArgumentException(sprintf('Invalid HTTP method "%s".', $method));
    }
}
