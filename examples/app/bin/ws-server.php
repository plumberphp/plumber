<?php

declare(strict_types=1);

use App\Realtime\WebSocket\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

// WS_TOKEN=… php examples/app/bin/ws-server.php [tcp://127.0.0.1:8081]
// WS_TOKEN: the secret every client sends as "Authorization: Bearer <WS_TOKEN>"; the server refuses to start without.
// WS_ALLOWED_ORIGINS: comma-separated Origin values a client may send (empty: none, so no browser gets in).
$token = (string) getenv('WS_TOKEN');
if ($token === '') {
    fwrite(STDERR, "Set WS_TOKEN to the secret clients send as Authorization: Bearer <WS_TOKEN>.\n");
    exit(1);
}
$origins = array_values(array_filter(array_map(trim(...), explode(',', (string) getenv('WS_ALLOWED_ORIGINS')))));
$server = new Server($argv[1] ?? 'tcp://127.0.0.1:8081', $token, allowedOrigins: $origins);
fwrite(STDERR, "WebSocket server on ws://{$server->address()}/json and /cbor\n");
$server->run();
