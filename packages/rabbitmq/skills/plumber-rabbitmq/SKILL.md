---
name: plumber-rabbitmq
description: Adds background jobs and async events to a Plumber PHP app with plumberphp/rabbitmq. Use when registering the RabbitMq extension in bootstrap.php, dispatching a job, writing a job handler or a worker script, publishing or subscribing to events, or splitting a webhook (marketplace orders) into queued intake and acceptance stages.
metadata:
  author: Nandor Dudas
  version: '2026.12.19'
---

# plumber-rabbitmq

`composer require plumberphp/rabbitmq`. Namespace `Plumber\RabbitMq`. Guide: https://plumberphp.dev/rabbitmq/

```php
// bootstrap.php; the RetryPolicy (Plumber\ValueObject) is shown with its defaults
$app->extend(new RabbitMq(
    'amqp://user:pass@host:5672/%2F',
    new RetryPolicy(maxAttempts: 3, backoffMs: 1_000, maxBackoffMs: 3_600_000),
));
```

It binds `Connection`, `Jobs` and `Worker` with `fallback()`: bind your own (a custom `Connection`) before
`extend()`. Nothing connects at boot.

1. **Dispatch**: `$jobs->dispatch(SendInvoice::class, ['order' => 7], queue: 'q', delayMs: 0)`. The job implements
   `Plumber\Contract\JobInterface` (`__invoke(array $payload): void`; name the payload's shape with a `@var` inside:
   a parameter can't narrow it) and is built by the container; any other class throws `InvalidArgumentException`.
   The payload must be JSON.
2. **Run** in a separate process, never the web worker, one process per queue:

   ```php
   $worker = (require __DIR__ . '/bootstrap.php')->container->get(Worker::class);
   $worker->run('q', maxJobs: 1_000);
   ```

3. **Idempotent handlers**: delivery is at least once. A failing job retries with backoff, then goes to
   `<queue>.failed`, which has no cap of its own: bound it with an operator policy (`rabbitmqctl
   set_operator_policy plumber-failed '\.failed$' '{"max-length":10000,"max-length-bytes":104857600}' --apply-to
   queues`), which applies on top of the app's own policies; not a plain policy, which loses to one of higher
   priority, nor a queue argument, which would clash with the queues already declared. A redelivered job (the worker died mid-run) counts as one failed run, so a deploy kill uses an
   attempt. A message naming a class that is not a job, or not a job envelope (a negative attempt count and a
   number JSON can't hold included), is parked before the container builds anything; retries and parked copies go
   to the queue the worker reads, whatever the message's `queue` says. Whoever can write to a queue runs any job
   with any payload: producers and workers get their own broker credentials.
4. **Events**: `$events->listen(OrderAccepted::class, EventPublisher::class)` (plumberphp/events) publishes to the
   topic exchange `plumber.events`, routing key = the class name with dots. Subscribe:
   `$subscriber->run('my.queue', '#.OrderAccepted', fn(string $event, array $data) => …, maxEvents: 0)`. A callback
   that throws, or an undecodable event, parks the event in `<queue>.failed` and the loop goes on. An event that
   kills the process has no attempt counter: it is redelivered without limit.
5. **Webhooks** (marketplace orders): the endpoint verifies the signature, dispatches the raw payload to
   `orders.intake` and answers. Intake normalizes and dedupes on a unique key, then dispatches to `orders.accept`,
   which accepts and publishes `OrderAccepted`. The flow is in https://plumberphp.dev/cookbook/background-jobs.

Event data must be JSON-encodable. The broker refusing a publish (a nack) throws `Exception\PublishRefused`.
