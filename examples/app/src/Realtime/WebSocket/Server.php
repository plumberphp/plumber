<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use InvalidArgumentException;
use JsonException;
use OverflowException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * A dependency-free WebSocket broadcast server: one process, one stream_select() loop, no PHP extension.
 *
 * Each path is a wire format (see Endpoint): /json speaks JSON in text frames, /cbor speaks CBOR in binary
 * frames only. A message sent to either is decoded, wrapped as `{from, data}` and sent to every client of the
 * same path, in that path's format.
 *
 * It is a separate long-running process on purpose: a request-per-worker runtime (php-fpm, FrankenPHP) holds a
 * worker for as long as a socket stays open. Run it with `php examples/app/bin/ws-server.php`.
 */
// A protocol state machine: it branches on input by nature.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:kan-defect
final class Server
{
    private const int MAX_HEADERS = 8_192;

    /** Queued output a peer may fall behind by before it is dropped. */
    private const int MAX_OUT = 4_194_304;

    private const int MAX_CONNECTIONS = 1_024;

    /** Seconds of silence after which a connection is dropped. */
    private const int IDLE_SECONDS = 300;

    /** @var resource */
    private mixed $listener;

    /** @var array<int, Connection> */
    private array $connections = [];

    private int $nextId = 1;

    /**
     * @param list<string> $allowedOrigins Origin header values a browser client may come from; empty allows any.
     *                                     Clients that send no Origin (not browsers) are always let in.
     *
     * @throws RuntimeException if the address cannot be bound
     */
    public function __construct(
        string $address = 'tcp://127.0.0.1:8081',
        private readonly int $maxPayload = 1_048_576,
        private readonly array $allowedOrigins = [],
    ) {
        $code = 0;
        $message = '';
        // The failure is reported through $code and $message: keep the warning out of the log.
        $listener = self::quietly(static fn(): mixed => stream_socket_server($address, $code, $message));

        if ($listener === false) {
            throw new RuntimeException("Cannot listen on {$address}: {$message} ({$code}).");
        }

        stream_set_blocking($listener, false);
        $this->listener = $listener;
    }

    /** The bound address, with the real port when it was bound to port 0. */
    public function address(): string
    {
        return (string) stream_socket_get_name($this->listener, remote: false);
    }

    public function run(): never
    {
        while (true) {
            $this->tick(1.0);
        }
    }

    /**
     * One pass of the loop: accept, read, write, drop. Waits at most $timeout seconds for something to do.
     */
    public function tick(float $timeout): void
    {
        $read = [$this->listener];
        $write = [];

        foreach ($this->connections as $connection) {
            $read[] = $connection->socket;

            if ($connection->out !== '') {
                $write[] = $connection->socket;
            }
        }

        $except = null;
        $seconds = (int) $timeout;

        if (stream_select($read, $write, $except, $seconds, (int) (($timeout - $seconds) * 1_000_000)) === false) {
            return;
        }

        foreach ($read as $socket) {
            if ($socket === $this->listener) {
                $this->accept();

                continue;
            }

            $connection = $this->connectionOf($socket);

            if ($connection !== null) {
                $this->receive($connection);
            }
        }

        foreach ($write as $socket) {
            // Dropped during the read pass (the peer closed with output still queued): nothing left to flush.
            $connection = $this->connectionOf($socket);

            if ($connection !== null) {
                $this->flush($connection);
            }
        }

        $this->dropIdle();
    }

    public function close(): void
    {
        foreach ($this->connections as $connection) {
            $this->drop($connection);
        }

        fclose($this->listener);
    }

    /**
     * Runs a socket call whose failure is its return value, with PHP's warning for it silenced.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private static function quietly(callable $call): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private function accept(): void
    {
        $socket = self::quietly(fn(): mixed => stream_socket_accept($this->listener, 0));

        if ($socket === false) {
            return;
        }

        if (count($this->connections) >= self::MAX_CONNECTIONS) {
            self::quietly(fn(): bool => fclose($socket));

            return;
        }

        stream_set_blocking($socket, false);
        $id = $this->nextId++;
        $this->connections[$id] = new Connection($id, $socket);
    }

    /**
     * @param resource $socket
     */
    private function connectionOf(mixed $socket): ?Connection
    {
        foreach ($this->connections as $connection) {
            if ($connection->socket === $socket) {
                return $connection;
            }
        }

        return null;
    }

    private function dropIdle(): void
    {
        $now = time();

        foreach ($this->connections as $connection) {
            if (($now - $connection->seenAt) > self::IDLE_SECONDS) {
                $this->drop($connection);
            }
        }
    }

    private function receive(Connection $connection): void
    {
        $data = fread($connection->socket, 65_536);

        if ($data === false || $data === '') {
            // Readable and empty: the peer closed (or the read failed).
            if (feof($connection->socket)) {
                $this->drop($connection);
            }

            return;
        }

        if ($connection->closing) {
            return; // after our Close, input is ignored
        }

        $connection->seenAt = time();
        $connection->in .= $data;

        try {
            if ($connection->endpoint === null && !$this->handshake($connection)) {
                return;
            }

            while (($frame = Frame::decode($connection->in, $this->maxPayload)) !== null) {
                $this->handle($connection, $frame);

                if ($connection->closing) {
                    return;
                }
            }
        } catch (UnexpectedValueException) {
            $this->closeWith($connection, CloseCode::ProtocolError); // protocol error
        } catch (Throwable $e) {
            // A bug, not a client error: only this connection goes, the server and its other clients carry on.
            error_log("WebSocket connection {$connection->id} dropped: {$e}");
            $this->drop($connection);
        }
    }

    private function flush(Connection $connection): void
    {
        $written = self::quietly(fn(): int|false => fwrite($connection->socket, $connection->out));

        if ($written === false) {
            $this->drop($connection);

            return;
        }

        $connection->out = substr($connection->out, $written);

        if ($connection->closing && $connection->out === '') {
            $this->drop($connection);
        }
    }

    private function drop(Connection $connection): void
    {
        unset($this->connections[$connection->id]);
        self::quietly(fn(): bool => fclose($connection->socket));
    }

    /**
     * @return bool whether the connection is upgraded (false: waiting for more bytes, or refused)
     */
    private function handshake(Connection $connection): bool
    {
        $end = strpos($connection->in, "\r\n\r\n");

        if ($end === false) {
            if (strlen($connection->in) > self::MAX_HEADERS) {
                $this->refuse($connection, '431 Request Header Fields Too Large');
            }

            return false;
        }

        $result = Handshake::parse(substr($connection->in, 0, $end), $this->allowedOrigins);
        $connection->in = substr($connection->in, $end + 4);

        if (is_string($result)) {
            $this->refuse($connection, $result);

            return false;
        }

        $endpoint = $connection->endpoint = $result->endpoint;
        $this->queue($connection, $result->response());
        $this->queue($connection, Frame::encode($endpoint->opcode(), $endpoint->encode([
            'welcome' => $connection->id,
        ])));

        return true;
    }

    private function refuse(Connection $connection, string $status): void
    {
        $connection->in = '';
        $connection->closing = true;
        $this->queue($connection, "HTTP/1.1 {$status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
    }

    private function handle(Connection $connection, Frame $frame): void
    {
        switch ($frame->opcode) {
            case Opcode::Ping:
                $this->queue($connection, Frame::encode(Opcode::Pong, $frame->payload));

                return;
            case Opcode::Pong:
                return;
            case Opcode::Close:
                $this->closeWith($connection, CloseCode::Normal);

                return;
            default:
                try {
                    $message = $connection->assemble($frame, $this->maxPayload);
                } catch (OverflowException) {
                    $this->closeWith($connection, CloseCode::MessageTooBig); // message too big

                    return;
                }

                if ($message !== null) {
                    $this->message($connection, ...$message);
                }
        }
    }

    private function message(Connection $connection, Opcode $opcode, string $payload): void
    {
        $endpoint = $connection->endpoint ?? throw new UnexpectedValueException('No handshake.');

        // /cbor takes binary frames only, /json text frames only.
        if ($opcode !== $endpoint->opcode()) {
            $this->closeWith($connection, CloseCode::UnsupportedData); // unsupported data

            return;
        }

        try {
            // @mago-expect analysis:mixed-assignment
            $data = $endpoint->decode($payload);
            // Encoded once for all, and before anything is sent: JSON's 1e999 decodes to INF, which it can't encode.
            $frame = Frame::encode($endpoint->opcode(), $endpoint->encode([
                'from' => $connection->id,
                'data' => $data,
            ]));
        } catch (InvalidArgumentException|JsonException) {
            $this->closeWith($connection, CloseCode::InvalidPayload); // invalid payload data

            return;
        }

        $this->broadcast($endpoint, $frame);
    }

    private function broadcast(Endpoint $endpoint, string $frame): void
    {
        foreach ($this->connections as $peer) {
            if ($peer->endpoint === $endpoint && !$peer->closing) {
                $this->queue($peer, $frame);
            }
        }
    }

    private function closeWith(Connection $connection, CloseCode $code): void
    {
        $connection->closing = true;
        $this->queue($connection, Frame::encode(Opcode::Close, pack('n', $code->value)));
    }

    /**
     * Every byte the server sends goes through here: a peer that doesn't read (and keeps pinging, or being
     * broadcast to) must not grow the server without bound, so past MAX_OUT it is dropped.
     */
    private function queue(Connection $connection, string $bytes): void
    {
        $connection->send($bytes);

        if (strlen($connection->out) > self::MAX_OUT) {
            $connection->closing = true; // receive() stops reading a dropped connection's buffered frames
            $this->drop($connection);
        }
    }
}
