<?php

declare(strict_types=1);

// Runs SapiEmitter in a real SAPI (php-cgi) so header() has an effect. Spec comes as JSON in $_SERVER['EMIT_SPEC']:
// {status, reason?, version?, headers: {name: [values]}, body, chunk?, preset?: ["Name: value"]}; preset lines are sent
// with header() before the emit, as another part of the application would.
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\SapiEmitter;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

/** @var array{status: int, reason?: string, version?: string, headers: array<string, list<string>>, body: string, chunk?: int, preset?: list<string>} $spec */
$spec = json_decode((string) getenv('EMIT_SPEC'), associative: true, flags: JSON_THROW_ON_ERROR);

foreach ($spec['preset'] ?? [] as $line) {
    header($line);
}

$factory = new HttpFactory();
$response = $factory->createResponse($spec['status'], $spec['reason'] ?? '')
    ->withProtocolVersion($spec['version'] ?? '1.1')
    ->withBody($factory->createStream($spec['body']));

foreach ($spec['headers'] as $name => $values) {
    foreach ($values as $value) {
        $response = $response->withAddedHeader((string) $name, $value);
    }
}

new SapiEmitter($spec['chunk'] ?? 8192)->emit($response);
