---
name: plumber-rabbitmq
description: Adds background jobs and async events to a Plumber PHP app with plumberphp/rabbitmq. Use when registering the RabbitMq extension in bootstrap.php, dispatching a job, writing a job handler or a worker script, publishing or subscribing to events, or splitting a webhook (marketplace orders) into queued intake and acceptance stages.
metadata:
  author: Nandor Dudas
  version: '2026.12.14'
---

# plumber-rabbitmq

`composer require plumberphp/rabbitmq`. Namespace `Plumber\RabbitMq`. Guide: https://plumberphp.dev/rabbitmq/

1. **Register**: `$app->extend(new RabbitMq('amqp://user:pass@host:5672/%2F', maxAttempts: 3, backoffMs: 1_000));`
   Binds `Connection`, `Jobs`, `Worker`; lazy, nothing connects at boot.
2. **Dispatch**: `$jobs->dispatch(Handler::class, ['k' => 'v'], queue: 'q', delayMs: 0)`. The handler is an invokable
   `__invoke(array $payload)` built by the container; the payload must be JSON.
3. **Run**: a separate process, `$app->container->get(Worker::class)->run('q', maxJobs: 1_000)`. Never in the web worker.
4. **Handlers are idempotent**: delivery is at least once. Failing jobs retry with backoff, then go to `<queue>.failed`.
   A redelivered job (the worker died mid-run) counts as one failed run, so a deploy kill uses an attempt; a
   `Subscriber` event that kills the process has no counter and is redelivered without limit.
5. **Events**: `$events->listen(Event::class, EventPublisher::class)` publishes to topic exchange `plumber.events`
   (routing key = class name with dots); `$subscriber->listen('my.queue', '#.Event', fn(string $event, array $data) => …)`.
6. **Webhooks** (Temu, Kaufland, WooCommerce): the endpoint verifies the signature, dispatches the raw payload to
   `orders.intake` and answers. Intake normalizes per marketplace and dedupes on a unique key, then dispatches to
   `orders.accept`, which accepts and publishes `OrderAccepted`. One worker process per queue.

Gotchas: bind a custom `Connection` *after* `extend()`; payloads and event data must be JSON-encodable; a `Subscriber`
callback that throws (or an undecodable event) parks the event in `<queue>.failed` and the loop goes on; the broker
refusing a publish (a nack) throws `PublishRefused`.
