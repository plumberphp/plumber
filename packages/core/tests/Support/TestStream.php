<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support;

use Override;
use Psr\Http\Message\StreamInterface;

/** A string-backed stream whose size and seekability can be hidden, and whose end can be withheld. */
final class TestStream implements StreamInterface
{
    private int $position = 0;

    /** @var list<int> the length asked of every read() */
    public array $reads = [];

    public function __construct(
        private readonly string $data,
        private readonly bool $seekable = true,
        private readonly bool $sizeKnown = true,
        private readonly bool $neverEof = false,
    ) {}

    #[Override]
    public function __toString(): string
    {
        return $this->data;
    }

    #[Override]
    public function close(): void {}

    #[Override]
    public function detach()
    {
        return null;
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->sizeKnown ? strlen($this->data) : null;
    }

    #[Override]
    public function tell(): int
    {
        return $this->position;
    }

    #[Override]
    public function eof(): bool
    {
        return !$this->neverEof && $this->position >= strlen($this->data);
    }

    #[Override]
    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->position = $offset;
    }

    #[Override]
    public function rewind(): void
    {
        $this->position = 0;
    }

    #[Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[Override]
    public function write(string $string): int
    {
        throw new \RuntimeException('Read-only.');
    }

    #[Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[Override]
    public function read(int $length): string
    {
        $this->reads[] = $length;
        $chunk = substr($this->data, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    #[Override]
    public function getContents(): string
    {
        return $this->read(PHP_INT_MAX);
    }

    #[Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }
}
