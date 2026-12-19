<?php

declare(strict_types=1);

namespace App\Realtime\Sse;

use Generator;
use Psr\Http\Message\StreamInterface as Stream;
use RuntimeException;

/**
 * A response body that is produced while it is sent: each event the generator yields becomes one SSE message.
 *
 * SapiEmitter echoes what read() returns and never flushes, so read() flushes the previous event first: the
 * client gets every event as it is produced. That means two buffers: PHP's own, which output_buffering starts every
 * request with (4096 bytes in serversideup/php), and the server's, the only one flush() empties.
 *
 * @phpstan-type Event array{data: mixed, event?: string, id?: string|int, retry?: int}
 */
final class EventStream implements Stream
{
    private bool $closed = false;

    private bool $started = false;

    /**
     * @param Generator<int, Event> $events
     * @param (callable(): void)|null $flush
     */
    public function __construct(
        private readonly Generator $events,
        private readonly mixed $flush = null,
    ) {}

    /**
     * @param Event $event
     */
    public static function format(array $event): string
    {
        $out = '';

        if (isset($event['id'])) {
            $out .= "id: {$event['id']}\n";
        }

        if (isset($event['event'])) {
            $out .= "event: {$event['event']}\n";
        }

        if (isset($event['retry'])) {
            $out .= "retry: {$event['retry']}\n"; // milliseconds the browser waits before it reconnects
        }

        $data = is_string($event['data']) ? $event['data'] : json_encode($event['data'], JSON_THROW_ON_ERROR);

        // A message line may not hold a newline: each line of the data is a `data:` field.
        foreach (explode("\n", $data) as $line) {
            $out .= "data: {$line}\n";
        }

        return $out . "\n";
    }

    // #region read
    private static function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }

    #[\Override]
    public function read(int $length): string
    {
        if ($this->eof()) {
            return '';
        }

        // Flush what the last read returned, then advance: next() is where a slow generator waits, so it must
        // not run before the previous event is on the wire.
        ($this->flush ?? self::flushOutput(...))();

        if ($this->started) {
            $this->events->next();
        }

        $this->started = true;

        return $this->events->valid() ? self::format($this->events->current()) : '';
    }

    // #endregion read

    #[\Override]
    public function eof(): bool
    {
        return $this->closed || $this->started && !$this->events->valid();
    }

    #[\Override]
    public function getContents(): string
    {
        $out = '';

        while (!$this->eof()) {
            $out .= $this->read(8_192);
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
    public function detach()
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
    public function tell(): int
    {
        throw new RuntimeException('An event stream has no position.');
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): never
    {
        throw new RuntimeException('An event stream is not seekable.');
    }

    #[\Override]
    public function rewind(): never
    {
        throw new RuntimeException('An event stream is not seekable.');
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): never
    {
        throw new RuntimeException('An event stream is read-only.');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return !$this->closed;
    }

    /**
     * @return mixed
     */
    #[\Override]
    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
