<?php

declare(strict_types=1);

namespace Plumber\Http\Internal;

use Override;
use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Http\Message\Stream;
use Psr\Http\Message\StreamInterface;

/**
 * The request body: php://input, opened on first use. Most requests (every GET) never read their body, so they never
 * open a stream for it. A php://input that cannot be opened is an empty body.
 *
 * @internal
 */
final class InputStream implements StreamInterface
{
    private ?StreamInterface $stream = null;

    /** @var resource|null php://input as readUpTo() left it (at its end), until the stream object takes it over */
    private $input;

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

    /**
     * Reads at most $length bytes of the body from its start in one call, without building the stream object around
     * php://input; whatever uses the body next still sees it from the start. Null when the stream was already in
     * use: read it through the stream methods then.
     *
     * @param positive-int $length
     */
    public function readUpTo(int $length): ?string
    {
        if ($this->stream !== null) {
            return null;
        }

        if ($this->input === null) {
            $this->input = self::open();
        } else {
            rewind($this->input);
        }

        if ($this->input === null) {
            $this->stream = Stream::fromString();

            return '';
        }

        $contents = stream_get_contents($this->input, $length);

        return $contents === false ? '' : $contents; // a body of "0" is a body
    }

    private function stream(): StreamInterface
    {
        if ($this->stream !== null) {
            return $this->stream;
        }

        $input = $this->input ?? self::open();
        if ($input === null) {
            return $this->stream = Stream::fromString();
        }

        $stream = new Stream($input);
        if ($this->input !== null && $stream->isSeekable()) {
            $stream->rewind(); // readUpTo() read it: what uses the stream next starts from the beginning
        }
        $this->input = null;

        return $this->stream = $stream;
    }

    /**
     * @return resource|null null when php://input cannot be opened
     */
    private static function open()
    {
        // @mago-expect lint:no-error-control-operator
        // The failure is the null returned; a set_error_handler() per request would cost more than the open itself.
        return @fopen(PhpStream::Input->value, FileMode::Read->value) ?: null;
    }
}
