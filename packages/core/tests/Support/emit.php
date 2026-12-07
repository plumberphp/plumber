<?php

declare(strict_types=1);

// Runs SapiEmitter in a real SAPI (php-cgi) so header() has an effect. Spec comes as JSON in $_SERVER['EMIT_SPEC']:
// {status, reason?, version?, headers: {name: [values]}, body, chunk?}
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Runtime\SapiEmitter;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var array{status: int, reason?: string, version?: string, headers: array<string, list<string>>, body: string, chunk?: int} $spec */
$spec = json_decode((string) getenv('EMIT_SPEC'), associative: true, flags: JSON_THROW_ON_ERROR);

$factory = new HttpFactory();
$response = $factory->createResponse($spec['status'], $spec['reason'] ?? '')
    ->withProtocolVersion($spec['version'] ?? '1.1')
    ->withBody($factory->createStream($spec['body']));

foreach ($spec['headers'] as $name => $values) {
    foreach ($values as $value) {
        $response = $response->withAddedHeader($name, $value);
    }
}

new SapiEmitter($spec['chunk'] ?? 8192)->emit($response);
