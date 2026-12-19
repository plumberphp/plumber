<?php

declare(strict_types=1);

use App\Realtime\WebSocket\{Frame, Opcode, Server};

/**
 * Floods a Server in this process, then connects one more client: php -d memory_limit=64M ws-flood.php <out|in>.
 *
 * - out: 40 clients that never read, and 1 MiB messages broadcast to them;
 * - in: 40 clients that each send most of a 2 MiB message, and never the rest.
 *
 * Prints one JSON line: whether the late client was let in, and the memory in use at the end.
 */
require dirname(__DIR__, 4) . '/vendor/autoload.php';

$flood = $argv[1] ?? 'out';
$server = new Server('tcp://127.0.0.1:0', 'flood-token');
$key = base64_encode(str_repeat('k', 16));
$connect = static function () use ($server, $key): mixed {
    $client = stream_socket_client('tcp://' . $server->address());
    stream_set_blocking($client, false);
    fwrite($client, "GET /json HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer flood-token\r\n\r\n");
    // The server accepts one client per tick, and the listen backlog is short.
    $server->tick(0);
    $server->tick(0);

    return $client;
};
$drain = static function (mixed $client): void {
    while (($read = @fread($client, 1_048_576)) !== false && $read !== '') {
        // a reader that keeps up
    }
};
// Writes until the server has every byte, or has dropped the client (fwrite() fails; 0 is a full buffer).
$send = static function (mixed $client, string $bytes, bool $reads = false) use ($server, $drain): void {
    while ($bytes !== '') {
        $written = @fwrite($client, $bytes);
        if ($written === false) {
            return;
        }

        $bytes = substr($bytes, $written);
        $server->tick(0);
        if ($reads) {
            $drain($client);
        }
    }
};

$clients = [];
for ($i = 0; $i < 40; $i++) {
    $clients[] = $connect();
}

if ($flood === 'out') {
    $sender = $connect();
    for ($m = 0; $m < 60; $m++) {
        $message = '{"x":"' . str_repeat(chr(97 + ($m % 26)), 1_000_000) . '"}';
        $send($sender, Frame::encode(Opcode::Text, $message, mask: true), reads: true);
        $server->tick(0);
        $drain($sender);
    }
} else {
    $first = Frame::encode(Opcode::Text, str_repeat('a', 1_000_000), mask: true);
    $unfinished = chr(ord($first[0]) & 0x7F) . substr($first, 1) // not the final frame
        . substr(Frame::encode(Opcode::Continuation, str_repeat('b', 1_040_000), mask: true), 0, -10);
    foreach ($clients as $client) {
        $send($client, $unfinished);
    }
}

$late = $connect();
$received = '';
for ($i = 0; $i < 100 && !str_contains($received, 'welcome'); $i++) {
    $server->tick(0.01);
    $received .= (string) @fread($late, 65_536);
}

echo json_encode(['welcome' => str_contains($received, 'welcome'), 'memory' => memory_get_usage()]), "\n";
