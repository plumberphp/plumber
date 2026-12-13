<?php

declare(strict_types=1);

use App\Realtime\WebSocket\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

// php examples/app/bin/ws-server.php [tcp://127.0.0.1:8081]
// WS_ALLOWED_ORIGINS: comma-separated Origin values a browser may connect from (empty: any).
$origins = array_values(array_filter(array_map(trim(...), explode(',', (string) getenv('WS_ALLOWED_ORIGINS')))));
$server = new Server($argv[1] ?? 'tcp://127.0.0.1:8081', allowedOrigins: $origins);
fwrite(STDERR, "WebSocket server on ws://{$server->address()}/json and /cbor\n");
$server->run();
