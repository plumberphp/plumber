<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use Override;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\RabbitMq\ValueObject\Config;
use Psr\Log\LoggerInterface;

/**
 * RabbitMQ for an app: jobs (Jobs to dispatch, Worker to run them, with retries and a dead queue) and events
 * (EventPublisher, Subscriber) over one lazily opened connection. register() binds Connection, Jobs and Worker
 * (EventPublisher and Subscriber autowire from Connection); nothing connects until one is used.
 *
 * ```php
 * $app->extend(new RabbitMq('amqp://user:pass@rabbitmq:5672'));
 * ```
 *
 * Run the worker in its own process (bin/worker.php: `$app->container->get(Worker::class)->run('default')`).
 */
final readonly class RabbitMq implements ExtensionInterface
{
    public Config $config;

    public function __construct(
        Config|string $config,
        private int $maxAttempts = 3,
        private int $backoffMs = 1_000,
    ) {
        $this->config = is_string($config) ? Config::fromDsn($config) : $config;
    }

    #[Override]
    public function register(App $app): void
    {
        $container = $app->container;
        $container->instance(Connection::class, new Connection($this->config));
        $container->set(Jobs::class, static fn(Container $c): Jobs => new Jobs($c->make(Connection::class)));
        $container->set(
            Worker::class,
            fn(Container $c): Worker => new Worker(
                $c->make(Connection::class),
                $c->make(Jobs::class),
                $c,
                $c->make(LoggerInterface::class),
                $this->maxAttempts,
                $this->backoffMs,
            ),
        );
    }
}
