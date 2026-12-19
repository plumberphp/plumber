<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use Override;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\RabbitMq\ValueObject\Config;
use Plumber\ValueObject\RetryPolicy;
use Psr\Log\LoggerInterface;

/**
 * RabbitMQ for an app: jobs (Jobs to dispatch, Worker to run them, with retries and a dead queue) and events
 * (EventPublisher, Subscriber) over one lazily opened connection. register() binds Connection, Jobs and Worker,
 * each unless the id is already bound: bind your own before extend() to replace one (EventPublisher and Subscriber
 * autowire from Connection). Nothing connects until one is used.
 *
 * ```php
 * $app->extend(new RabbitMq('amqp://user:pass@rabbitmq:5672'));
 * ```
 *
 * Run the worker in its own process (bin/queue-worker.php: `$app->container->get(Worker::class)->run('default')`).
 * $retry is how it retries a job that throws: `new RabbitMq($dsn, new RetryPolicy(maxAttempts: 5))`.
 */
final readonly class RabbitMq implements ExtensionInterface
{
    private Config $config;

    /**
     * @throws \InvalidArgumentException when $config is a string that is not an amqp:// or amqps:// DSN.
     */
    public function __construct(
        #[\SensitiveParameter]
        Config|string $config,
        private RetryPolicy $retry = new RetryPolicy(),
    ) {
        $this->config = is_string($config) ? Config::fromDsn($config) : $config;
    }

    #[Override]
    public function register(App $app): void
    {
        $app->container->fallback([
            Connection::class => fn(): Connection => new Connection($this->config),
            Jobs::class => static fn(Container $c): Jobs => new Jobs($c->make(Connection::class)),
            Worker::class => fn(Container $c): Worker => new Worker(
                $c->make(Connection::class),
                $c,
                $c->make(LoggerInterface::class),
                $this->retry,
            ),
        ]);
    }
}
