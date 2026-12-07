<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;

use function preg_match;
use function sprintf;

/**
 * Protocol version, headers and body shared by every PSR-7 message. Withers clone with the changed property;
 * only the body stream is mutable.
 */
abstract readonly class AbstractMessage implements MessageInterface
{
    protected Headers $headers;

    protected StreamInterface $body;

    protected string $protocolVersion;

    public function __construct(Headers $headers, ?StreamInterface $body, string $protocolVersion)
    {
        $this->headers = $headers;
        $this->body = $body ?? Stream::fromString();
        $this->protocolVersion = self::assertProtocol($protocolVersion);
    }

    #[\Override]
    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    #[\Override]
    #[\NoDiscard]
    public function withProtocolVersion(string $version): static
    {
        return clone($this, ['protocolVersion' => self::assertProtocol($version)]);
    }

    /**
     * @return array<array-key, list<string>> a numeric header name is an int key
     */
    #[\Override]
    public function getHeaders(): array
    {
        return $this->headers->all();
    }

    #[\Override]
    public function hasHeader(string $name): bool
    {
        return $this->headers->has($name);
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getHeader(string $name): array
    {
        return $this->headers->get($name);
    }

    #[\Override]
    public function getHeaderLine(string $name): string
    {
        return $this->headers->line($name);
    }

    /**
     * @param string|array<array-key, string> $value
     *
     * @throws InvalidArgumentException for an invalid header name or value
     */
    #[\Override]
    #[\NoDiscard]
    public function withHeader(string $name, mixed $value): static
    {
        return clone($this, ['headers' => $this->headers->with($name, $value)]);
    }

    /**
     * @param string|array<array-key, string> $value
     *
     * @throws InvalidArgumentException for an invalid header name or value
     */
    #[\Override]
    #[\NoDiscard]
    public function withAddedHeader(string $name, mixed $value): static
    {
        return clone($this, ['headers' => $this->headers->withAdded($name, $value)]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withoutHeader(string $name): static
    {
        return clone($this, ['headers' => $this->headers->without($name)]);
    }

    #[\Override]
    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    #[\Override]
    #[\NoDiscard]
    public function withBody(StreamInterface $body): static
    {
        return clone($this, ['body' => $body]);
    }

    private static function assertProtocol(string $version): string
    {
        return preg_match('/^[0-9](?:\.[0-9])?$/D', $version) === 1
            ? $version
            : throw new InvalidArgumentException(sprintf('Invalid HTTP protocol version "%s".', $version));
    }
}
