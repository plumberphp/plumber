<?php

declare(strict_types=1);

namespace Plumber\Redis;

use Override;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Predis\Client;
use Predis\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Redis for an app. register() binds, unless the id is already registered, Predis's ClientInterface and the PSR-16
 * CacheInterface (Cache) unless the id is already registered, and always Queue. Predis connects on the first
 * command, so a FrankenPHP worker boots without Redis.
 * The client is yours too, for anything else Redis does: counters, locks, rate limits, a key-value store.
 *
 * ```php
 * $app->extend(new Redis('redis://redis:6379/0'));
 * ```
 */
final readonly class Redis implements ExtensionInterface
{
    /**
     * @param string $dsn redis://[:password@]host[:port][/database] (rediss:// for TLS)
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $dsn = 'redis://127.0.0.1:6379/0',
        private int $maxAttempts = 3,
        private int $backoffMs = 1_000,
        private int $maxBackoffMs = 3_600_000,
    ) {}

    #[Override]
    public function register(App $app): void
    {
        $container = $app->container;
        if (!$container->has(ClientInterface::class)) {
            $container->set(ClientInterface::class, fn(): ClientInterface => new Client($this->dsn));
        }

        if (!$container->has(CacheInterface::class)) {
            $container->set(
                CacheInterface::class,
                static fn(Container $c): Cache => new Cache($c->make(ClientInterface::class)),
            );
        }

        $container->set(
            Queue::class,
            fn(Container $c): Queue => new Queue(
                $c->make(ClientInterface::class),
                $c,
                $c->make(LoggerInterface::class),
                $this->maxAttempts,
                $this->backoffMs,
                maxBackoffMs: $this->maxBackoffMs,
            ),
        );
    }
}
