<?php

declare(strict_types=1);

use Plumber\RabbitMq\ValueObject\Config;

it('reads a DSN', function (): void {
    $config = Config::fromDsn('amqp://ada:p%40ss@mq.internal:5673/%2Fshop');

    expect($config->host)
        ->toBe('mq.internal')
        ->and($config->port)
        ->toBe(5_673)
        ->and($config->user)
        ->toBe('ada')
        ->and($config->password())
        ->toBe('p@ss')
        ->and($config->vhost)
        ->toBe('/shop');
});

it('defaults port, credentials and vhost', function (): void {
    $config = Config::fromDsn('amqp://mq');

    expect([$config->port, $config->user, $config->password(), $config->vhost])->toBe([5_672, 'guest', 'guest', '/']);
});

it('rejects anything that is not an amqp DSN', function (string $dsn): void {
    Config::fromDsn($dsn);
})->with(['http://mq', 'mq:5672', 'amqp://'])->throws(InvalidArgumentException::class);

it('reads amqps and heartbeat, defaulting the TLS port', function (): void {
    $config = Config::fromDsn('amqps://mq?heartbeat=30');

    expect([$config->tls, $config->port, $config->heartbeat])->toBe([true, 5_671, 30]);
});

it('keeps the password out of dumps, exports and serialization', function (): void {
    $config = Config::fromDsn('amqp://ada:hunter2@mq');

    expect(print_r($config, true))->not->toContain('hunter2')
        ->and(var_export($config, true))->not->toContain('hunter2')
        ->and(fn() => serialize($config))->toThrow(Exception::class)
        ->and($config->password())->toBe('hunter2');
});
