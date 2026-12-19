<?php

declare(strict_types=1);

namespace Plumber\Http\Message;

use InvalidArgumentException;
use Plumber\Http\Enum\FileMode;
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
use function strlen;
use function strpbrk;
use function substr;
use function substr_replace;

/**
 * A PSR-7 stream over a PHP stream resource, or over a string.
 *
 * fromString() keeps its content in a string and opens a php://temp only when something asks for the resource
 * (detach(), getMetadata()), seeks past the end, or writes it beyond 2 MiB (where php://temp would move to a file).
 * Most bodies are a JSON document written once and read once: a string serves them without a stream, its buffers,
 * or a second copy of the content. Mutable by nature; detach() and close() leave it unusable.
 */
// Two streams in one class, a string and a resource, so that fromString() keeps returning a Stream.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:kan-defect
final class Stream implements StreamInterface
{
    /** Where php://temp moves its content to a file; a string stream grown past it does the same. */
    private const int MEMORY_LIMIT = 2 * 1_024 * 1_024;

    /** The fopen() mode letters that open a stream for reading: `r`, or `+` after any letter. */
    private const string READ_LETTERS = 'r+';

    /** The fopen() mode letters that open a stream for writing: `w`, `a`, `x`, `c`, or `+` after `r`. */
    private const string WRITE_LETTERS = 'waxc+';

    /** @var resource|null */
    private $resource;

    /** The content of a string stream; null for a resource stream, or a detached or closed one. */
    private ?string $buffer = null;

    /** The position in $buffer, never past its end. */
    private int $position = 0;

    private bool $seekable = false;

    private bool $readable = false;

    private bool $writable = false;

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
        // Any open stream resource gets here, its mode whatever opened it chose (`w+b` for php://temp, `r+` for a
        // socket, `rb+`): more than FileMode's cases, so the letters decide.
        $this->readable = strpbrk($mode, characters: self::READ_LETTERS) !== false;
        $this->writable = strpbrk($mode, characters: self::WRITE_LETTERS) !== false;
    }

    /**
     * A readable, writable and seekable stream holding $content, positioned at its start.
     */
    public static function fromString(string $content = ''): self
    {
        $stream = clone self::$empty ??= self::empty();
        $stream->buffer = $content;

        return $stream;
    }

    /**
     * Opens a file, or one of PHP's own streams (`PhpStream::Temp->value`), as $mode says.
     *
     * @throws RuntimeException when the file cannot be opened
     */
    public static function fromFile(string $filename, FileMode $mode = FileMode::Read): self
    {
        $resource = StreamIo::attempt(
            static fn(): mixed => fopen($filename, $mode->value),
            sprintf('Cannot open "%s" with mode "%s".', $filename, $mode->value),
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
        if ($this->buffer !== null) {
            $this->position = strlen($this->buffer);

            return $this->buffer;
        }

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
        $this->buffer = null; // nothing was opened, so nothing to close
        $resource = $this->detach();
        // Closed elsewhere, a resource would make fclose() throw, and __destruct() with it.
        if (is_resource($resource)) {
            fclose($resource);
        }
    }

    #[\Override]
    public function detach()
    {
        $resource = $this->buffer !== null ? $this->materialize() : $this->resource;

        $this->resource = null;
        $this->seekable = false;
        $this->readable = false;
        $this->writable = false;

        return $resource;
    }

    #[\Override]
    public function getSize(): ?int
    {
        if ($this->buffer !== null) {
            return strlen($this->buffer);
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
        if ($this->buffer !== null) {
            return $this->position;
        }

        $position = ftell($this->open());

        return $position === false ? throw new RuntimeException('Cannot determine the stream position.') : $position;
    }

    #[\Override]
    public function eof(): bool
    {
        if ($this->buffer !== null) {
            return $this->position >= strlen($this->buffer);
        }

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

        if ($this->buffer !== null) {
            $target = match ($whence) {
                SEEK_SET => $offset,
                SEEK_CUR => $this->position + $offset,
                SEEK_END => strlen($this->buffer) + $offset,
                default => -1,
            };
            if ($target >= 0 && $target <= strlen($this->buffer)) {
                $this->position = $target;

                return;
            }

            // Past the end or invalid: php://temp decides, as it did before the content was a string.
            $this->materialize();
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
        if ($this->buffer !== null && ($this->position + strlen($string)) <= self::MEMORY_LIMIT) {
            $length = strlen($string);
            $this->buffer = $this->position === strlen($this->buffer)
                ? $this->buffer . $string
                : substr_replace($this->buffer, $string, $this->position, $length);
            $this->position += $length;

            return $length;
        }

        $resource = $this->buffer !== null ? $this->materialize() : $this->open();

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
        if ($length < 0) {
            throw new RuntimeException('Cannot read a negative number of bytes.');
        }

        if ($this->buffer !== null) {
            $chunk = substr($this->buffer, $this->position, $length);
            $this->position += strlen($chunk);

            return $chunk;
        }

        $resource = $this->readableResource();

        return $length === 0
            ? ''
            : StreamIo::attempt(static fn(): string|false => fread($resource, $length), 'Cannot read from the stream.');
    }

    #[\Override]
    public function getContents(): string
    {
        if ($this->buffer !== null) {
            $rest = $this->position === 0 ? $this->buffer : substr($this->buffer, $this->position);
            $this->position = strlen($this->buffer);

            return $rest;
        }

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
        if ($this->buffer !== null) {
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
        return $this->resource ?? throw new RuntimeException('Stream is detached.');
    }

    /**
     * Moves a string stream's content into php://temp, at the same position.
     *
     * @return resource
     *
     * @throws RuntimeException when php://temp cannot be opened or written
     */
    private function materialize()
    {
        $resource = StreamIo::temp((string) $this->buffer);
        fseek($resource, $this->position);
        $this->buffer = null;
        $this->position = 0;

        return $this->resource = $resource;
    }

    /**
     * The empty string stream fromString() clones: readable, writable and seekable.
     */
    private static function empty(): self
    {
        $stream = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        $stream->buffer = '';
        $stream->seekable = true;
        $stream->readable = true;
        $stream->writable = true;

        return $stream;
    }
}
