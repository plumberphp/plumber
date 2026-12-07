<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\ValueObject\Headers;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;

use function array_key_exists;
use function is_array;
use function is_object;

/**
 * Immutable PSR-7 server request.
 */
final readonly class ServerRequest extends AbstractRequest implements ServerRequestInterface
{
    /** @var array<array-key, mixed> */
    private array $serverParams;

    /** @var array<array-key, mixed> */
    private array $cookieParams;

    /** @var array<array-key, mixed> */
    private array $queryParams;

    /** @var array<array-key, mixed> */
    private array $uploadedFiles;

    private array|object|null $parsedBody;

    /** @var array<string, mixed> */
    private array $attributes;

    /**
     * @param Headers|array<array-key, string|list<string>> $headers
     * @param array<array-key, mixed> $serverParams
     *
     * @throws InvalidArgumentException for an invalid method, URI, header or protocol version
     */
    public function __construct(
        string $method,
        UriInterface|string $uri = '',
        array $serverParams = [],
        Headers|array $headers = [],
        ?StreamInterface $body = null,
        string $protocolVersion = '1.1',
    ) {
        parent::__construct(
            $method,
            $uri instanceof UriInterface ? $uri : new Uri($uri),
            $headers instanceof Headers ? $headers : Headers::from($headers),
            $body,
            $protocolVersion,
        );

        $this->serverParams = $serverParams;
        $this->cookieParams = [];
        $this->queryParams = [];
        $this->uploadedFiles = [];
        $this->parsedBody = null;
        $this->attributes = [];
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getCookieParams(): array
    {
        return $this->cookieParams;
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    #[\Override]
    #[\NoDiscard]
    public function withCookieParams(array $cookies): static
    {
        return clone($this, ['cookieParams' => $cookies]);
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    #[\Override]
    #[\NoDiscard]
    public function withQueryParams(array $query): static
    {
        return clone($this, ['queryParams' => $query]);
    }

    /**
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function getUploadedFiles(): array
    {
        return $this->uploadedFiles;
    }

    /**
     * @param array<array-key, mixed> $uploadedFiles
     *
     * @throws InvalidArgumentException when the tree contains something other than UploadedFileInterface leaves
     */
    #[\Override]
    #[\NoDiscard]
    public function withUploadedFiles(array $uploadedFiles): static
    {
        self::assertUploadedFiles($uploadedFiles);

        return clone($this, ['uploadedFiles' => $uploadedFiles]);
    }

    /**
     * @return null|array<array-key, mixed>|object
     */
    #[\Override]
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    /**
     * @param mixed $data null, an array or an object
     *
     * @throws InvalidArgumentException for any other type
     */
    #[\Override]
    #[\NoDiscard]
    public function withParsedBody(mixed $data): static
    {
        if ($data !== null && !is_array($data) && !is_object($data)) {
            throw new InvalidArgumentException('The parsed body must be null, an array or an object.');
        }

        return clone($this, ['parsedBody' => $data]);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[\Override]
    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    #[\Override]
    #[\NoDiscard]
    public function withAttribute(string $name, mixed $value): static
    {
        $attributes = $this->attributes;
        $attributes[$name] = $value;

        return clone($this, ['attributes' => $attributes]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withoutAttribute(string $name): static
    {
        $attributes = $this->attributes;
        unset($attributes[$name]);

        return clone($this, ['attributes' => $attributes]);
    }

    /**
     * @param array<array-key, mixed> $files
     */
    private static function assertUploadedFiles(array $files): void
    {
        foreach ($files as $file) {
            match (true) {
                $file instanceof UploadedFileInterface => null,
                is_array($file) => self::assertUploadedFiles($file),
                default => throw new InvalidArgumentException(
                    'Uploaded files must be UploadedFileInterface instances or nested arrays of them.',
                ),
            };
        }
    }
}
