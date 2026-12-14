<?php

declare(strict_types=1);

// Runs SapiEmitter in a real SAPI (php-cgi) so header() has an effect. Spec comes as JSON in $_SERVER['EMIT_SPEC']:
// {status, reason?, version?, headers: {name: [values]}, body, chunk?, preset?: ["Name: value"], seekable?, sizeKnown?,
// handler?, zlib?}; preset lines are sent with header() before the emit, as another part of the application would; seekable
// and sizeKnown describe the body stream; handler starts an output buffer with that callback first ("ob_gzhandler"), zlib turns on zlib.output_compression.
use Plumber\Http\Factory\HttpFactory;
use Plumber\Runtime\SapiEmitter;
use Plumber\Tests\Support\TestStream;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

/** @var array{status: int, reason?: string, version?: string, headers: array<string, list<string>>, body: string, chunk?: int, preset?: list<string>, seekable?: bool, sizeKnown?: bool, handler?: callable-string, zlib?: bool} $spec */
$spec = json_decode((string) getenv('EMIT_SPEC'), associative: true, flags: JSON_THROW_ON_ERROR);

foreach ($spec['preset'] ?? [] as $line) {
    header($line);
}

if ($spec['zlib'] ?? false) {
    ini_set('zlib.output_compression', '1');
}

if (isset($spec['handler'])) {
    ob_start($spec['handler']);
}

$factory = new HttpFactory();
$body = ($spec['seekable'] ?? true) && ($spec['sizeKnown'] ?? true)
    ? $factory->createStream($spec['body'])
    : new TestStream($spec['body'], seekable: $spec['seekable'] ?? true, sizeKnown: $spec['sizeKnown'] ?? true);
$response = $factory->createResponse($spec['status'], $spec['reason'] ?? '')
    ->withProtocolVersion($spec['version'] ?? '1.1')
    ->withBody($body);

foreach ($spec['headers'] as $name => $values) {
    foreach ($values as $value) {
        $response = $response->withAddedHeader((string) $name, $value);
    }
}

new SapiEmitter($spec['chunk'] ?? 8_192)->emit($response);
