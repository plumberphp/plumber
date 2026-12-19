<?php

declare(strict_types=1);

use Plumber\Redis\Cache;
use Plumber\Redis\Queue;
use Plumber\Redis\Redis;
use Plumber\Tests\Support\TestApp;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;

require_once __DIR__ . '/../Support/redis.php';

it('binds the client, a PSR-16 cache and the queue, shared and lazy', function (): void {
    // Nothing listens on port 1: binding and resolving must not connect.
    $app = TestApp::make()->extend(new Redis('redis://127.0.0.1:1/0'));
    $container = $app->container;

    expect($container->get(ClientInterface::class))
        ->toBe($container->get(ClientInterface::class))
        ->and($container->get(CacheInterface::class))
        ->toBeInstanceOf(Cache::class)
        ->and($container->get(CacheInterface::class))
        ->toBe($container->get(CacheInterface::class))
        ->and($container->get(Queue::class))
        ->toBe($container->get(Queue::class));
});

it('keeps a client that the app bound itself', function (): void {
    $app = TestApp::make();
    $client = new Predis\Client('redis://127.0.0.1:1/0');
    $app->container->instance(ClientInterface::class, $client);
    $app->extend(new Redis());

    expect($app->container->get(ClientInterface::class))->toBe($client);
});

it('caches through the app', function (): void {
    $client = redisTestClient() ?? $this->markTestSkipped(
        'No Redis: docker compose -f compose.services.yaml up -d --wait',
    );
    $app = TestApp::make();
    $app->container->instance(ClientInterface::class, $client);
    $app->extend(new Redis());
    $cache = $app->container->get(CacheInterface::class);

    $cache->set('app-test', ['ok' => true], 5);

    expect($cache->get('app-test'))->toBe(['ok' => true]);
    $cache->delete('app-test');
});

it('keeps a queue and a cache that the app bound before extend()', function (): void {
    $app = TestApp::make();
    $client = new Predis\Client('redis://127.0.0.1:1/0');
    $queue = new Queue($client, $app->container, new Psr\Log\NullLogger(), prefix: 'mine:');
    $cache = new Cache($client, 'mine:');
    $app->container->instance(Queue::class, $queue);
    $app->container->instance(CacheInterface::class, $cache);
    $app->extend(new Redis());

    expect($app->container->get(Queue::class))->toBe($queue)
        ->and($app->container->get(CacheInterface::class))->toBe($cache);
});

it('writes the cache and the queue under the prefix it is given', function (): void {
    $client = redisTestClient() ?? $this->markTestSkipped(
        'No Redis: docker compose -f compose.services.yaml up -d --wait',
    );
    $prefix = 'test:' . bin2hex(random_bytes(4)) . ':';
    $app = TestApp::make();
    $app->container->instance(ClientInterface::class, $client);
    $app->extend(new Redis(prefix: $prefix));

    try {
        $app->container->get(CacheInterface::class)->set('k', 1);
        $app->container->get(Queue::class)->dispatch(RedisPrefixJob::class);

        expect($client->exists("{$prefix}cache:k"))->toBe(1)
            ->and($client->llen("{$prefix}queue:default"))->toBe(1);
    } finally {
        $keys = $client->keys("{$prefix}*");
        $keys === [] || $client->del($keys);
    }
});

it('never shows the DSN, which may hold the password, when dumped or serialized', function (): void {
    $redis = new Redis('redis://:hunter2@redis:6379/0');

    expect(print_r($redis, true))->not->toContain('hunter2')
        ->and(var_export($redis, true))->not->toContain('hunter2')
        ->and(fn() => serialize($redis))->toThrow(Exception::class);
});

it('refuses a persistent connection, which would hand what a dead request left on it to the next', function (string $dsn): void {
    expect(fn() => new Redis($dsn))->toThrow(
        InvalidArgumentException::class,
        'A persistent Redis connection outlives the request',
    );
})->with([
    'persistent=1' => ['redis://127.0.0.1:6379/0?persistent=1'],
    'an id: persistent too' => ['redis://127.0.0.1:6379/0?persistent=pool'],
    'an array: persistent too' => ['redis://127.0.0.1:6379/0?persistent[]=1'],
    'TLS' => ['rediss://127.0.0.1:6380/0?persistent=on'],
    'tcp://' => ['tcp://127.0.0.1:6379?persistent=yes'],
    'a socket' => ['unix:///var/run/redis.sock?persistent=true'],
]);

it('takes a DSN that asks for no persistent connection', function (string $dsn): void {
    expect(new Redis($dsn))->toBeInstanceOf(Redis::class);
})->with([
    'redis://127.0.0.1:6379/0',
    'redis://127.0.0.1:6379/0?persistent=0',
    'redis://127.0.0.1:6379/0?persistent=false',
    'redis://127.0.0.1:6379/0?persistent=',
    'redis://127.0.0.1:6379/0?timeout=0.5',
]);

it('leaves a DSN Predis cannot parse to fail where it always has, when the client is built', function (): void {
    $app = TestApp::make()->extend(new Redis('redis://:6379'));

    expect(fn() => $app->container->get(ClientInterface::class))->toThrow(InvalidArgumentException::class);
});

it('never quotes the DSN when it refuses one', function (): void {
    try {
        new Redis('redis://:hunter2@redis:6379/0?persistent=1');
    } catch (InvalidArgumentException $error) {
        expect($error->getMessage())->not->toContain('hunter2')
            ->and($error->getTraceAsString())->not->toContain('hunter2');

        return;
    }

    throw new LogicException('Not refused.');
});

final class RedisPrefixJob implements Plumber\Contract\JobInterface
{
    public function __invoke(array $payload): void {}
}
