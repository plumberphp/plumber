<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use OverflowException;
use UnexpectedValueException;

/**
 * One client of the Server: its socket, what it has sent but the server has not parsed yet, what the server
 * has queued but the socket has not taken yet, and the message it is in the middle of.
 */
final class Connection
{
    public string $in = '';

    public string $out = '';

    /** Set once the handshake is done. */
    public ?Endpoint $endpoint = null;

    /** Close once the queued output is written. */
    public bool $closing = false;

    /** Unix time of the last bytes received. */
    public int $seenAt;

    /** hrtime() when it connected: its handshake is due a fixed time after, however it trickles bytes. */
    public readonly int $openedAt;

    private ?Opcode $fragmentOpcode = null;

    private string $fragments = '';

    /**
     * The client's address, by which the server counts its connections waiting on a handshake: an IPv6 /64 is one
     * address, since whoever has one of its addresses usually has them all, and an IPv4 address mapped into IPv6
     * is that IPv4 address.
     */
    public readonly string $peer;

    /**
     * @param resource $socket
     */
    public function __construct(
        public readonly int $id,
        public readonly mixed $socket,
    ) {
        $this->seenAt = time();
        $this->openedAt = (int) hrtime(true);
        $name = (string) stream_socket_get_name($socket, remote: true);
        $host = trim(substr($name, 0, (int) strrpos($name, ':')), '[]');
        $address = inet_pton($host);
        $this->peer = match (true) {
            $address === false || strlen($address) === 4 => $host,
            str_starts_with($address, str_repeat("\0", 10) . "\xff\xff") => (string) inet_ntop(substr($address, 12)),
            default => bin2hex(substr($address, 0, 8)) . '::/64',
        };
    }

    /**
     * Adds a data frame to the message in progress.
     *
     * @return array{Opcode, string}|null the message (its first frame's opcode and the whole payload) once its
     *                                    final frame is in, null while more is to come
     *
     * @throws UnexpectedValueException for a frame out of order
     * @throws OverflowException when the message grows past $max bytes
     */
    public function assemble(Frame $frame, int $max): ?array
    {
        if ($frame->opcode === Opcode::Continuation) {
            $this->fragmentOpcode ?? throw new UnexpectedValueException('Continuation without a message.');
        } elseif ($this->fragmentOpcode !== null) {
            throw new UnexpectedValueException('New message inside a fragmented one.');
        } else {
            $this->fragmentOpcode = $frame->opcode;
        }

        $this->fragments .= $frame->payload;

        if (strlen($this->fragments) > $max) {
            throw new OverflowException('Message too big.');
        }

        if (!$frame->final) {
            return null;
        }

        $message = [$this->fragmentOpcode, $this->fragments];
        $this->fragmentOpcode = null;
        $this->fragments = '';

        return $message;
    }

    public function send(string $bytes): void
    {
        $this->out .= $bytes;
    }

    /** Bytes it holds: input not parsed yet, the message in assembly, output not written yet. */
    public function size(): int
    {
        return strlen($this->in) + strlen($this->fragments) + strlen($this->out);
    }

    /** Lets go of everything it holds: the connection is dropped. */
    public function free(): void
    {
        $this->in = '';
        $this->out = '';
        $this->fragments = '';
        $this->fragmentOpcode = null;
    }
}
