<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use OverflowException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * A dependency-free WebSocket broadcast server: one process, one stream_select() loop, no PHP extension.
 *
 * Each path is a wire format (see Endpoint): /json speaks JSON in text frames, /cbor speaks CBOR in binary
 * frames only. A message sent to either is checked to be one value of that format, never decoded, and sent as it
 * came, wrapped as `{from, data}`, to every client of the same path. Only a client that sends the token gets in, and
 * none whose Origin isn't listed: a browser can't send the token, so serve one with a short-lived ticket of its own.
 * Past its memory budget (a quarter of memory_limit), it drops the connections that hold the most bytes: a flood of
 * clients that never read, or never finish a message, ends them, not the process.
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

    /** Memory budget when PHP has no memory_limit. */
    private const int DEFAULT_BUDGET = 67_108_864;

    /**
     * stream_select() fails for every call once a descriptor numbered FD_SETSIZE (1024) or more is in it, so the
     * clients, the listener, STDIN/OUT/ERR and a few files must stay below that.
     */
    private const int MAX_CONNECTIONS = 1_000;

    /**
     * Connections one address may have waiting on their handshake. The handshake deadline frees a slot, but a host
     * that reconnects at once would keep them all; a client that has sent the token no longer counts.
     */
    private const int MAX_WAITING_PER_PEER = 16;

    /** Seconds of silence after which a connection is dropped. */
    private const int IDLE_SECONDS = 300;

    /** @var resource */
    private mixed $listener;

    /** @var array<int, Connection> */
    private array $connections = [];

    private int $nextId = 1;

    /** Bytes of memory in use past which the connections holding the most are dropped. */
    private readonly int $memoryBudget;

    /**
     * @param string $token the secret each client sends as `Authorization: Bearer <token>`; empty lets nobody in
     * @param list<string> $allowedOrigins the Origin values a client may send; a client that sends another is refused
     * @param ?int $memoryBudget bytes of memory in use the server keeps under (default: a quarter of memory_limit,
     *                           which PHP counts in the 2 MiB chunks it takes from the system: buffers of a megabyte
     *                           or so fill them unevenly, and the server's chunks reached twice its budget)
     * @param float $handshakeTimeout seconds a client has, from connecting, to finish its handshake
     *
     * @throws RuntimeException if the address cannot be bound
     */
    public function __construct(
        string $address,
        #[\SensitiveParameter]
        private readonly string $token,
        private readonly int $maxPayload = 1_048_576,
        private readonly array $allowedOrigins = [],
        ?int $memoryBudget = null,
        private readonly float $handshakeTimeout = 10.0,
    ) {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        $this->memoryBudget = $memoryBudget ?? ($limit > 0 ? intdiv($limit, 4) : self::DEFAULT_BUDGET);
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
            $this->dropIdle(); // or a failing select (a signal, a descriptor past FD_SETSIZE) would keep them all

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

        $connection = new Connection($this->nextId, $socket);
        $waiting = array_filter(
            $this->connections,
            static fn(Connection $c): bool => $c->endpoint === null && $c->peer === $connection->peer,
        );

        if (count($this->connections) >= self::MAX_CONNECTIONS || count($waiting) >= self::MAX_WAITING_PER_PEER) {
            self::quietly(fn(): bool => fclose($socket));

            return;
        }

        stream_set_blocking($socket, false);
        $this->connections[$this->nextId++] = $connection;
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
        // Before its handshake a client is nobody: it gets a fixed time, not one that each byte it sends renews.
        $opened = (int) hrtime(true) - (int) ($this->handshakeTimeout * 1_000_000_000);

        foreach ($this->connections as $connection) {
            if (
                ($now - $connection->seenAt) > self::IDLE_SECONDS
                || $connection->endpoint === null && $connection->openedAt < $opened
            ) {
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
        $this->shed();

        if (!isset($this->connections[$connection->id])) {
            return; // dropped to stay within the memory budget
        }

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
        // Cut short, the output it shared with every peer (a broadcast) is now a copy of its own: count it.
        $this->shed();

        if ($connection->closing && $connection->out === '') {
            $this->drop($connection);
        }
    }

    private function drop(Connection $connection): void
    {
        if (!isset($this->connections[$connection->id])) {
            return;
        }

        unset($this->connections[$connection->id]);
        // A broadcast in progress or receive() may still hold it: closing makes them leave it alone, and its
        // buffers go now, not when the last of them lets go.
        $connection->closing = true;
        $connection->free();
        self::quietly(fn(): bool => fclose($connection->socket));
    }

    /**
     * Per-peer bounds don't bound the process: past the memory budget, the connections holding the most bytes
     * (unparsed input, a message in assembly, unwritten output) are dropped until the server is back under it. A
     * broadcast is one string every peer shares until a peer that falls behind needs a copy of its own, so
     * memory_get_usage() is the measure, not a sum of buffer lengths, and a write cut short checks it too.
     */
    private function shed(): void
    {
        while (memory_get_usage() > $this->memoryBudget) {
            $biggest = null;

            foreach ($this->connections as $connection) {
                if ($biggest === null || $connection->size() > $biggest->size()) {
                    $biggest = $connection;
                }
            }

            if ($biggest === null || $biggest->size() === 0) {
                return; // the connections hold nothing: the memory is in use elsewhere
            }

            $this->drop($biggest);
        }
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

        $result = Handshake::parse(substr($connection->in, 0, $end), $this->token, $this->allowedOrigins);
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

        // Checked, not decoded, and passed on as it came: a message decoded to PHP values can take 200 times its size
        // (a list of a list of …), and re-encoded can fail (JSON's 1e999 decodes to INF, which it can't encode).
        if (!$endpoint->accepts($payload)) {
            $this->closeWith($connection, CloseCode::InvalidPayload); // invalid payload data

            return;
        }

        // Encoded once for all peers, who share the string.
        $this->broadcast($endpoint, Frame::encode($endpoint->opcode(), $endpoint->wrap($connection->id, $payload)));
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
        if (!isset($this->connections[$connection->id])) {
            return; // dropped
        }

        $connection->send($bytes);

        if (strlen($connection->out) > self::MAX_OUT) {
            $this->drop($connection);
        }

        $this->shed();
    }
}
