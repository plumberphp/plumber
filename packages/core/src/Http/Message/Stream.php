<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Internal\StreamIo;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

use function fclose;
use function feof;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function get_resource_type;
use function is_resource;
use function preg_match;
use function sprintf;
use function stream_get_contents;
use function stream_get_meta_data;

/**
 * A PSR-7 stream over a PHP stream resource. Mutable by nature; detach() and close() leave it unusable.
 */
final class Stream implements StreamInterface
{
    /** @var resource|null */
    private $resource;

    private bool $seekable = false;

    private bool $readable = false;

    private bool $writable = false;

    /**
     * @param resource $resource
     *
     * @throws InvalidArgumentException when the argument is not an open stream resource
     */
    public function __construct($resource)
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new InvalidArgumentException('Stream needs an open stream resource.');
        }

        $meta = stream_get_meta_data($resource);
        $mode = $meta['mode'];

        $this->resource = $resource;
        $this->seekable = $meta['seekable'];
        $this->readable = preg_match('/[r+]/', $mode) === 1;
        $this->writable = preg_match('/[waxc+]/', $mode) === 1;
    }

    public static function fromString(string $content = ''): self
    {
        $resource = StreamIo::attempt(static fn(): mixed => fopen(
            filename: 'php://temp',
            mode: 'r+',
        ), 'Cannot open a temporary stream.');
        $stream = new self($resource);

        if ($content !== '') {
            $stream->write($content);
            $stream->rewind();
        }

        return $stream;
    }

    /**
     * @throws InvalidArgumentException for an invalid mode
     * @throws RuntimeException when the file cannot be opened
     */
    public static function fromFile(string $filename, string $mode = 'r'): self
    {
        if (preg_match('/^[rwaxc][bt+]*$/D', $mode) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid stream mode "%s".', $mode));
        }

        $resource = StreamIo::attempt(
            static fn(): mixed => fopen($filename, $mode),
            sprintf('Cannot open "%s" with mode "%s".', $filename, $mode),
        );

        return new self($resource);
    }

    public function __destruct()
    {
        $this->close();
    }

    #[\Override]
    public function __toString(): string
    {
        try {
            if ($this->seekable) {
                $this->rewind();
            }

            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    #[\Override]
    public function close(): void
    {
        if ($this->resource !== null) {
            $resource = $this->resource;
            $this->detach();
            fclose($resource);
        }
    }

    #[\Override]
    public function detach()
    {
        $resource = $this->resource;

        $this->resource = null;
        $this->seekable = false;
        $this->readable = false;
        $this->writable = false;

        return $resource;
    }

    #[\Override]
    public function getSize(): ?int
    {
        if ($this->resource === null) {
            return null;
        }

        $stats = fstat($this->resource);

        return $stats === false ? null : $stats['size'];
    }

    #[\Override]
    public function tell(): int
    {
        $position = ftell($this->open());

        return $position === false ? throw new RuntimeException('Cannot determine the stream position.') : $position;
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->resource === null || feof($this->resource);
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if (!$this->seekable) {
            throw new RuntimeException($this->resource === null ? 'Stream is detached.' : 'Stream is not seekable.');
        }

        if (fseek($this->open(), $offset, $whence) === -1) {
            throw new RuntimeException(sprintf('Cannot seek to offset %d (whence %d).', $offset, $whence));
        }
    }

    #[\Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[\Override]
    public function isWritable(): bool
    {
        return $this->writable;
    }

    #[\Override]
    public function write(string $string): int
    {
        $resource = $this->open();

        if (!$this->writable) {
            throw new RuntimeException('Stream is not writable.');
        }

        return StreamIo::attempt(static fn(): int|false => fwrite($resource, $string), 'Cannot write to the stream.');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return $this->readable;
    }

    #[\Override]
    public function read(int $length): string
    {
        $resource = $this->readableResource();

        return match (true) {
            $length < 0 => throw new RuntimeException('Cannot read a negative number of bytes.'),
            $length === 0 => '',
            default => StreamIo::attempt(static fn(): string|false => fread(
                $resource,
                $length,
            ), 'Cannot read from the stream.'),
        };
    }

    #[\Override]
    public function getContents(): string
    {
        $resource = $this->readableResource();

        return StreamIo::attempt(static fn(): string|false => stream_get_contents(
            $resource,
        ), 'Cannot read the stream contents.');
    }

    /**
     * @return mixed
     */
    #[\Override]
    public function getMetadata(?string $key = null)
    {
        if ($this->resource === null) {
            return $key === null ? [] : null;
        }

        $meta = stream_get_meta_data($this->resource);

        return $key === null ? $meta : $meta[$key] ?? null;
    }

    /**
     * @return resource
     *
     * @throws RuntimeException when the stream is detached or not readable
     */
    private function readableResource()
    {
        $resource = $this->open();

        return $this->readable ? $resource : throw new RuntimeException('Stream is not readable.');
    }

    /**
     * @return resource
     *
     * @throws RuntimeException when the stream was closed or detached
     */
    private function open()
    {
        return $this->resource ?? throw new RuntimeException('Stream is detached.');
    }
}
