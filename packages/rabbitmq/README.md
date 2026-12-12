# plumberphp/rabbitmq

RabbitMQ for [Plumber PHP](https://plumberphp.dev): background **jobs** (retries with backoff, a failed queue,
delays) and **events** over a topic exchange, on one lazily opened connection.

```sh
composer require plumberphp/rabbitmq
```

```php
use Plumber\RabbitMq\Jobs;
use Plumber\RabbitMq\RabbitMq;
use Plumber\RabbitMq\Worker;

$app->extend(new RabbitMq('amqp://user:pass@rabbitmq:5672'));

// in a handler: queue it, answer at once
$app->container->get(Jobs::class)->dispatch(SendInvoice::class, ['order' => 42], queue: 'mail');

// in bin/worker.php, a separate process: run them
$app->container->get(Worker::class)->run('mail');
```

`SendInvoice` is a class with `__invoke(array $payload)`, built by the container on every job.

Documentation: [Plumber PHP → RabbitMQ](https://plumberphp.dev/rabbitmq/), including a marketplace order-intake
flow (webhook → intake → acceptance). Agent skill: `skills/plumber-rabbitmq`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/rabbitmq`).
Issues and pull requests go there.
