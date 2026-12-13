<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use Override;
use Plumber\Http\Message\Stream;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The request body: php://input, opened on first use. Most requests (every GET) never read their body, so they never
 * open a stream for it. A php://input that cannot be opened is an empty body.
 *
 * @internal
 */
final class InputStream implements StreamInterface
{
    private ?StreamInterface $stream = null;

    #[Override]
    public function __toString(): string
    {
        return $this->stream()->__toString();
    }

    #[Override]
    public function close(): void
    {
        $this->stream()->close();
    }

    #[Override]
    public function detach()
    {
        return $this->stream()->detach();
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->stream()->getSize();
    }

    #[Override]
    public function tell(): int
    {
        return $this->stream()->tell();
    }

    #[Override]
    public function eof(): bool
    {
        return $this->stream()->eof();
    }

    #[Override]
    public function isSeekable(): bool
    {
        return $this->stream()->isSeekable();
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->stream()->seek($offset, $whence);
    }

    #[Override]
    public function rewind(): void
    {
        $this->stream()->rewind();
    }

    #[Override]
    public function isWritable(): bool
    {
        return $this->stream()->isWritable();
    }

    #[Override]
    public function write(string $string): int
    {
        return $this->stream()->write($string);
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->stream()->isReadable();
    }

    #[Override]
    public function read(int $length): string
    {
        return $this->stream()->read($length);
    }

    #[Override]
    public function getContents(): string
    {
        return $this->stream()->getContents();
    }

    /**
     * @return mixed
     */
    #[Override]
    public function getMetadata(?string $key = null)
    {
        return $this->stream()->getMetadata($key);
    }

    private function stream(): StreamInterface
    {
        if ($this->stream !== null) {
            return $this->stream;
        }

        try {
            return $this->stream = Stream::fromFile('php://input');
        } catch (Throwable) {
            return $this->stream = Stream::fromString();
        }
    }
}
