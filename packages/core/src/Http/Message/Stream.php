<?php

declare(strict_types=1);

namespace Plumber\Http\Message;

use InvalidArgumentException;
use Plumber\Http\Internal\StreamIo;
use Psr\Http\Message\StreamInterface;
use ReflectionClass;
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
use function sprintf;
use function stream_get_contents;
use function stream_get_meta_data;
use function strpbrk;

/**
 * A PSR-7 stream over a PHP stream resource. Mutable by nature; detach() and close() leave it unusable.
 *
 * An empty fromString() stream opens its php://temp only once something is written, sought or detached: the
 * default body of every message is such a stream, and most of them are replaced without being touched.
 */
final class Stream implements StreamInterface
{
    /** @var resource|null */
    private $resource;

    private bool $seekable = false;

    private bool $readable = false;

    private bool $writable = false;

    /** An empty php://temp stream that is not opened yet. */
    private bool $pending = false;

    private static ?self $empty = null;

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
        $this->readable = strpbrk($mode, characters: 'r+') !== false;
        $this->writable = strpbrk($mode, characters: 'waxc+') !== false;
    }

    /**
     * @throws RuntimeException when the temporary stream cannot be opened or written
     */
    public static function fromString(string $content = ''): self
    {
        $stream = clone self::$empty ??= self::pending();

        if ($content !== '') {
            $stream->materialize($content);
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
        $this->pending = false; // nothing was opened, so nothing to close
        $resource = $this->detach();
        // Closed elsewhere, a resource would make fclose() throw, and __destruct() with it.
        if (is_resource($resource)) {
            fclose($resource);
        }
    }

    #[\Override]
    public function detach()
    {
        $resource = $this->pending ? $this->materialize() : $this->resource;

        $this->resource = null;
        $this->seekable = false;
        $this->readable = false;
        $this->writable = false;

        return $resource;
    }

    #[\Override]
    public function getSize(): ?int
    {
        if ($this->pending) {
            return 0;
        }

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
        if ($this->pending) {
            $this->materialize();
        }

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
        return (
            $this->resource
            ?? ($this->pending ? $this->materialize() : throw new RuntimeException('Stream is detached.'))
        );
    }

    /**
     * @return resource
     *
     * @throws RuntimeException when php://temp cannot be opened or written
     */
    private function materialize(string $content = '')
    {
        $this->pending = false;

        return $this->resource = StreamIo::temp($content);
    }

    /**
     * The empty stream fromString() clones: readable, writable and seekable, with nothing opened yet.
     */
    private static function pending(): self
    {
        $stream = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        $stream->pending = true;
        $stream->seekable = true;
        $stream->readable = true;
        $stream->writable = true;

        return $stream;
    }
}
