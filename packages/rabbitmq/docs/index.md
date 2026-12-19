---
description: "plumberphp/rabbitmq: queued jobs with retries and a failed queue, a worker process, and events over a topic exchange."
---

# RabbitMQ

`plumberphp/rabbitmq` moves work out of the request. A **job** is a `Plumber\Contract\JobInterface` class plus a JSON
payload on a durable queue; a queue worker process runs it, retries the ones that fail and parks the ones that keep
failing. An **event** is published to a topic exchange for anyone who bound a queue to it. It builds on
[php-amqplib](https://github.com/php-amqplib/php-amqplib).

```sh
composer require plumberphp/rabbitmq
```

```php
use Plumber\RabbitMq\RabbitMq;
use Plumber\ValueObject\RetryPolicy;

$app->extend(new RabbitMq(
    'amqp://user:pass@rabbitmq:5672/%2F',
    new RetryPolicy(maxAttempts: 5, backoffMs: 2_000),
));
```

`extend()` binds `Connection`, `Jobs` and `Worker`, each unless you bound it first; `EventPublisher` and `Subscriber`
autowire. Nothing connects until a service is used, so a FrankenPHP worker boots without a broker.

## Jobs

```php
final readonly class SendInvoice implements JobInterface
{
    public function __construct(private Mailer $mailer) {}   // from the container, on every job

    public function __invoke(array $payload): void
    {
        $this->mailer->invoice($payload['order']);
    }
}

$jobs->dispatch(SendInvoice::class, ['order' => 42], queue: 'mail');
$jobs->dispatch(SendInvoice::class, ['order' => 43], queue: 'mail', delayMs: 60_000);
```

Run the queue worker in its own process, not in the FrankenPHP worker:

```php
// bin/queue-worker.php
$app->container->get(Worker::class)->run('mail', maxJobs: 1_000);   // restart it now and then to bound memory
```

- **At least once.** A job can run twice (a crash after the handler, before the acknowledgement), so handlers are
  idempotent. One job is in flight per worker; start more processes for more parallelism.
- **Only jobs.** `dispatch()` throws `InvalidArgumentException` for a class that doesn't implement `JobInterface`.
- **Retries.** A job that throws is published again as the `RetryPolicy` says: after `backoffMs`, then twice as long
  each time, capped at `maxBackoffMs`, up to `maxAttempts` runs (by default 3, 1 s then 2 s apart). Then it lands in
  `<queue>.failed` with the error. The worker keeps going.
- **Crashes count.** A job redelivered after the worker died mid-job counts as one failed run, so it can't loop for
  ever.
- **Delays** wait in `<queue>.delay.<ms>`, dead-lettered back to `<queue>`, so a long delay never blocks a short one.
- **TLS and heartbeat.** `amqps://user:pass@host/%2F?heartbeat=30` connects over TLS. The heartbeat is off by default:
  a job longer than twice the interval would lose the connection.
- A message that isn't a job envelope (a negative attempt count and a number JSON can't hold included) is parked in
  `<queue>.failed`, unrun. Retries and parked copies go to the queue the worker reads, whatever the message's `queue`
  says. A broker nack throws `Exception\PublishRefused`.
- **Trust.** Whoever can write to a queue runs any job class with any payload: give producers and workers their own
  broker credentials.
- **A cap on `<queue>.failed`.** It has no limit of its own: set one with an operator policy, which applies on top of
  any policy of yours (a plain one loses to another of higher priority) and drops the oldest beyond it,
  `rabbitmqctl set_operator_policy plumber-failed '\.failed$' '{"max-length":10000,"max-length-bytes":104857600}' --apply-to queues`.

## Events

```php
$events->listen(OrderAccepted::class, EventPublisher::class);   // plumberphp/events: publish what happens
```

`EventPublisher` is a PSR-14 listener. It publishes `{"event", "data"}` to the topic exchange `plumber.events`, with
the class name in dots as the routing key (`App.Order.OrderAccepted`). Another process binds its own queue:

```php
$subscriber->run('warehouse.orders', '#.OrderAccepted', function (string $event, array $data): void {
    // ...
}, maxEvents: 0);   // 0: never stop; restart it now and then like a worker
```

`*` matches one word of the key, `#` any number. The queue is durable, so events published while no subscriber runs
wait in it. An event that can't be decoded, or whose callback throws, is parked in `<queue>.failed`.
Events have no attempt counter: one that kills the subscriber is handled again, without limit.

To split a webhook into queued stages (intake, then acceptance), see [Background jobs](/cookbook/background-jobs).
