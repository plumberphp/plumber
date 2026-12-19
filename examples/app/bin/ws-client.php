<?php

declare(strict_types=1);

use App\{Realtime\Cbor, Realtime\WebSocket\Frame, Realtime\WebSocket\Opcode};

require dirname(__DIR__) . '/vendor/autoload.php';

// WS_TOKEN=… php examples/app/bin/ws-client.php [cbor|json] [message]: sends one message, prints what the server sends
// for 2s.
$format = $argv[1] ?? 'cbor';
$message = ['hello' => $argv[2] ?? 'world', 'n' => 42, 'pi' => 3.14, 'ok' => true];
$token = (string) getenv('WS_TOKEN');

$code = 0;
$error = '';
$socket = stream_socket_client('tcp://127.0.0.1:8081', $code, $error, timeout: 2)
?: throw new RuntimeException("{$error} ({$code})");
$key = base64_encode(random_bytes(16));
fwrite(
    $socket,
    "GET /{$format} HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
    . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer {$token}\r\n\r\n",
);

$buffer = '';
$deadline = microtime(true) + 2;
$sent = false;

stream_set_timeout($socket, 0, 200_000);

while (microtime(true) < $deadline && !feof($socket)) {
    $buffer .= (string) fread($socket, 65_536);

    if (!$sent && ($end = strpos($buffer, "\r\n\r\n")) !== false) {
        $buffer = substr($buffer, $end + 4);
        $sent = true;
        fwrite(
            $socket,
            $format === 'cbor'
                ? Frame::encode(Opcode::Binary, Cbor::encode($message), mask: true)
                : Frame::encode(Opcode::Text, json_encode($message, JSON_THROW_ON_ERROR), mask: true),
        );
    }

    // Server frames are unmasked, so decode them by hand: all of ours are < 126 bytes or 16-bit long.
    while (strlen($buffer) >= 2) {
        $length = ord($buffer[1]);
        $head = 2;

        if ($length === 126) {
            if (strlen($buffer) < 4) {
                break;
            }

            $length = unpack('n', substr($buffer, 2, 2))[1];
            $head = 4;
        }

        if (strlen($buffer) < ($head + $length)) {
            break;
        }

        $payload = substr($buffer, $head, $length);
        $buffer = substr($buffer, $head + $length);
        // @mago-expect analysis:mixed-assignment
        $value = $format === 'cbor' ? Cbor::decode($payload) : json_decode($payload, true);
        echo json_encode($value), ' (', $length, " bytes on the wire)\n";
    }
}
