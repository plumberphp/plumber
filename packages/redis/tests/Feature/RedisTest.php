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
