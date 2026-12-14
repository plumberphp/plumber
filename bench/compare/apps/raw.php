<?php

// No framework: the floor for the HTTP runs (same JSON, same headers as the apps send).
declare(strict_types=1);

return [
    'name' => 'raw',
    'build' => static fn(string $scenario): object => new stdClass(),
    'run' => static function (object $app): void {
        $json = '{"message":"Hello, world!"}';
        header('Content-Type: application/json');
        header('Content-Length: ' . strlen($json));
        echo $json;
    },
];
