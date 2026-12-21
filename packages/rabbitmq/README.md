# plumberphp/rabbitmq

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/rabbitmq)](https://packagist.org/packages/plumberphp/rabbitmq)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/rabbitmq)](https://packagist.org/packages/plumberphp/rabbitmq/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/rabbitmq/php)](https://packagist.org/packages/plumberphp/rabbitmq)
[![License](https://img.shields.io/packagist/l/plumberphp/rabbitmq)](LICENSE)

RabbitMQ for [Plumber PHP](https://plumberphp.dev): background **jobs** (retries with backoff, a failed queue,
delays) and **events** over a topic exchange, on one lazily opened connection.

```sh
composer require plumberphp/rabbitmq
```

It needs PHP 8.5 with the `sockets` and `mbstring` extensions (php-amqplib uses them), `plumberphp/core` and a
RabbitMQ server.

```php
use Plumber\{RabbitMq\Jobs, RabbitMq\RabbitMq, RabbitMq\Worker};

$app->extend(new RabbitMq('amqp://user:pass@rabbitmq:5672'));

// in a handler: queue it, answer at once
$app->container->get(Jobs::class)->dispatch(SendInvoice::class, ['order' => 42], queue: 'mail');

// in bin/queue-worker.php, a separate process: run them
$app->container->get(Worker::class)->run('mail');
```

`SendInvoice` implements `Plumber\Contract\JobInterface` (`__invoke(array $payload): void`), built by the container on
every job.

Documentation: [Plumber PHP → RabbitMQ](https://plumberphp.dev/rabbitmq/), including a marketplace order-intake
flow (webhook → intake → acceptance). Agent skill: `skills/plumber-rabbitmq`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/rabbitmq`).
Issues and pull requests go there.
