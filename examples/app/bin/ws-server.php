<?php

declare(strict_types=1);

use App\Realtime\WebSocket\Server;

require dirname(__DIR__) . '/vendor/autoload.php';

// php examples/app/bin/ws-server.php [tcp://127.0.0.1:8081]
$server = new Server($argv[1] ?? 'tcp://127.0.0.1:8081');
fwrite(STDERR, "WebSocket server on ws://{$server->address()}/json and /cbor\n");
$server->run();
