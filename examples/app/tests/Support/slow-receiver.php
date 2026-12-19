<?php

declare(strict_types=1);

/**
 * A webhook receiver that answers one request badly: php slow-receiver.php <answer>. Prints the port it listens on,
 * on 127.0.0.1, then reads the request and answers:
 *
 * - status-drip: a 200 status line, one byte every 250 ms;
 * - body-drip: a 200 at once, then its 16-byte body one byte every 250 ms;
 * - body-flood: a 200 with a 64 MiB body, as fast as it is read;
 * - header-flood: a 200 with 8 MiB of headers, as fast as they are read;
 * - informational: a 100 Continue, then a 200;
 * - refusal: a 503.
 */
$answer = $argv[1] ?? 'refusal';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "{$error}\n");
    exit(1);
}
echo parse_url('tcp://' . stream_socket_get_name($server, remote: false), PHP_URL_PORT), "\n";
flush();

$client = stream_socket_accept($server, timeout: 10);
if ($client === false) {
    exit(1);
}
$request = '';
while (!str_contains($request, "\r\n\r\n") && ($read = fread($client, 8_192)) !== false && $read !== '') {
    $request .= $read;
}
$length = preg_match('#^Content-Length: (\d+)#mi', $request, $match) === 1 ? (int) $match[1] : 0;
while (strlen($request) - strpos($request, "\r\n\r\n") - 4 < $length && ($read = fread($client, 8_192)) !== false && $read !== '') {
    $request .= $read;
}

// Each write stops at the first one that fails: the client has hung up.
$send = static fn(string ...$chunks): bool => array_all($chunks, static fn(string $chunk): bool => @fwrite($client, $chunk) !== false);
$drip = static fn(string $bytes): bool => array_all(str_split($bytes), static function (string $byte) use ($send): bool {
    usleep(250_000);

    return $send($byte);
});
$repeat = static fn(string $chunk, int $times): bool => array_all(range(1, $times), static fn(): bool => $send($chunk));

match ($answer) {
    'status-drip' => $drip("HTTP/1.1 200 OK\r\n\r\n"),
    'body-drip' => $send("HTTP/1.1 200 OK\r\nContent-Length: 16\r\n\r\n") && $drip(str_repeat('x', 16)),
    'body-flood' => $send("HTTP/1.1 200 OK\r\nContent-Length: 67108864\r\n\r\n") && $repeat(str_repeat('x', 1_048_576), 64),
    'header-flood' => $send("HTTP/1.1 200 OK\r\n")
        && $repeat(str_repeat('X-Padding: ' . str_repeat('x', 117) . "\r\n", 8_192), 8)
        && $send("Content-Length: 0\r\n\r\n"),
    'informational' => $send("HTTP/1.1 100 Continue\r\n\r\n", "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n"),
    default => $send("HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n"),
};
fclose($client);
