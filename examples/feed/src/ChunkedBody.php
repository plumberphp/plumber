<?php

declare(strict_types=1);

namespace Feed;

use Closure;
use Iterator;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A response body made while it is sent: the pieces come from an iterator (a generator), one at a time.
 *
 * SapiEmitter echoes what read() returns and never flushes. So before this body asks for the next piece, which may
 * wait on a query, it flushes what went out so far: PHP's output buffer (output_buffering, 4096 bytes in
 * serversideup/php), then the server's. The client gets every piece as soon as it is made. When the client is gone,
 * it stops asking for pieces: no query runs for nobody.
 *
 * Except the very first flush, held until $firstFlushAt bytes have gone out: a compressing proxy picks on the first
 * flush whether to compress at all, and Caddy's `encode` sends the whole response uncompressed when fewer than its
 * minimum_length (512 bytes) are there by then. For an XML feed that is 20 times the bytes on a slow line.
 */
final class ChunkedBody implements StreamInterface
{
    private string $buffer = '';

    private bool $started = false;

    private bool $closed = false;

    /** Bytes read() handed out so far. */
    private int $sent = 0;

    /**
     * @param Iterator<mixed, string> $chunks
     * @param ?Closure(): void $flush defaults to ob_flush() and flush()
     * @param ?Closure(): bool $aborted defaults to connection_aborted()
     */
    public function __construct(
        private readonly Iterator $chunks,
        private readonly ?Closure $flush = null,
        private readonly ?Closure $aborted = null,
        private readonly int $firstFlushAt = 1_024,
    ) {}

    #[\Override]
    public function read(int $length): string
    {
        while ($this->buffer === '' && !$this->eof()) {
            $this->pull();
        }

        $out = substr($this->buffer, offset: 0, length: $length);
        $this->buffer = substr($this->buffer, strlen($out));
        $this->sent += strlen($out);

        return $out;
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->closed || $this->buffer === '' && $this->started && !$this->chunks->valid();
    }

    #[\Override]
    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(65_536);
        }

        return $out;
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->getContents();
    }

    #[\Override]
    public function close(): void
    {
        $this->closed = true;
    }

    #[\Override]
    public function detach(): null
    {
        $this->closed = true;

        return null;
    }

    #[\Override]
    public function getSize(): null
    {
        return null;
    }

    #[\Override]
    public function tell(): never
    {
        throw new RuntimeException('A streamed body has no position.');
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): never
    {
        throw new RuntimeException('A streamed body is not seekable.');
    }

    #[\Override]
    public function rewind(): never
    {
        throw new RuntimeException('A streamed body is not seekable.');
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): never
    {
        throw new RuntimeException('A streamed body is read-only.');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return !$this->closed;
    }

    #[\Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    // #region pull
    private function pull(): void
    {
        if ($this->started) {
            if ($this->sent >= $this->firstFlushAt) {
                ($this->flush ?? self::flushOutput(...))();
                if (($this->aborted ?? static fn(): bool => connection_aborted() === 1)()) {
                    $this->closed = true;

                    return;
                }
            }

            $this->chunks->next();
        }

        $this->started = true;
        $this->buffer = $this->chunks->valid() ? $this->chunks->current() ?? '' : '';
    }

    private static function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }

    // #endregion pull
}
