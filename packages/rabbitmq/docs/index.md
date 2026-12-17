---
description: "plumberphp/rabbitmq: queued jobs with retries and a failed queue, events over a topic exchange, and a marketplace order-intake flow from webhook to acceptance."
---

# RabbitMQ

`plumberphp/rabbitmq` moves work out of the request. A **job** is an invokable class plus a JSON payload on a
durable queue; a **worker** process runs them, retries the ones that fail and parks the ones that keep failing.
An **event** is published to a topic exchange for anyone who bound a queue to it. It builds on
[php-amqplib](https://github.com/php-amqplib/php-amqplib).

```sh
composer require plumberphp/rabbitmq
```

```php
use Plumber\RabbitMq\RabbitMq;

$app->extend(new RabbitMq('amqp://user:pass@rabbitmq:5672/%2F', maxAttempts: 5, backoffMs: 2_000));
```

`register()` binds `Connection`, `Jobs` and `Worker`; `EventPublisher` and `Subscriber` autowire from the
connection. Nothing connects until a service is used, so a FrankenPHP worker boots without a broker and a dropped
connection is reopened by the next call. Bind your own `Connection` after `extend()` to override it.

## Jobs

```php
final readonly class SendInvoice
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

Run the worker in its own process, not in the web worker:

```php
// bin/worker.php
$app->container->get(Worker::class)->run('mail', maxJobs: 1_000);   // restart it now and then to bound memory
```

- **At least once.** A job can run twice (a crash after the handler, before the acknowledgement), so handlers are
  idempotent. One job is in flight per worker (prefetch 1); start more processes for more parallelism.
- **Retries.** A job that throws is published again after `backoffMs << (attempt - 1)` (1 s, 2 s, 4 s, …; the shift stops at 20) up to
  `maxAttempts` runs in total, then lands in `<queue>.failed` with the error. The worker keeps going.
- **Crashes count.** A job the broker redelivers (the worker died while running it: out of memory, `exit()`, a kill, a
  deploy's SIGKILL) is not run again at once: it counts as one failed run, then is republished with the backoff or, at
  `maxAttempts`, parked in `<queue>.failed`, so a job that crashes the worker cannot loop for ever. The price: a
  deploy that kills a worker mid-job uses one of that job's attempts (as it does on Redis), and a job redelivered after
  a lost connection waits one backoff. Events have no attempt counter: only a thrown error parks an event, so one
  that kills the subscriber process is redelivered and handled again, without limit.
- **Delays** wait in `<queue>.delay.<ms>`, a queue whose messages all expire together and are dead-lettered back
  to `<queue>`: per-queue TTL, so a long delay never blocks a short one behind it.
  A delay rounds up to 100 ms below a second and to the whole second from there, so computed delays cannot create queues without end.
- **TLS and heartbeat**: `amqps://user:pass@host/%2F?heartbeat=30` connects over TLS (port 5671). The heartbeat is off by default: nothing sends one while a job runs, so a job longer than twice the interval loses the connection. A publish on a connection a proxy dropped while idle reconnects and retries once, so delivery is at least once.
- A message that is not a job envelope is parked in `<queue>.failed` with the reason (its body base64-encoded under `raw`). A parked job moved back to its queue by hand starts afresh: its `error` is dropped and its attempts reset. A failed retry publish (the broker's fault, not the job's) requeues the job and stops the worker. The broker refusing a publish (a nack) throws `PublishRefused`.

## Events

```php
$events->listen(OrderAccepted::class, EventPublisher::class);   // plumberphp/events: publish what happens
```

`EventPublisher` is a PSR-14 listener: it publishes `{"event", "data"}` to the durable topic exchange
`plumber.events`, routing key the class name with dots (`App.Order.OrderAccepted`); `data` is `jsonSerialize()` or
the public properties. Another process (or service) binds its own queue and listens:

```php
$subscriber->listen('warehouse.orders', '#.OrderAccepted', function (string $event, array $data): void {
    // ...
});
```

`*` matches one word of the key, `#` any number. The queue is durable and named by you: events published while no
consumer runs wait in it. An event that cannot be decoded, or whose callback throws, is parked in
`<queue>.failed` (its body base64-encoded under `raw`, with the error) and the loop goes on; `listen()` stops only
when the event could not be parked (the broker's failure, the event stays in the queue) or a reconnect replaced the
channel, and returns the number of events handled.

## Order intake from marketplaces

Temu, Kaufland, WooCommerce and the like call a webhook for every order, and call it again when they get no answer
in time. Do not do the order's work in that request. Split it into stages with a queue between each:

```text
 marketplace ──POST──▶ 1. webhook ──▶ orders.intake ──▶ 2. intake ──▶ orders.accept ──▶ 3. accept ──▶ event
                          verify,        durable           normalize,     durable          checks, confirm   OrderAccepted
                          queue raw,                       dedupe,                         to the marketplace,  (topic exchange)
                          answer                           store                           reserve stock
```

1. **Webhook** (`POST /webhooks/{marketplace}`): verify the signature, queue the raw payload and answer. It
   touches no database and no other service, so a marketplace retry storm cannot time it out.
2. **Intake** (`orders.intake`): one marketplace-specific normalizer turns the payload into your order shape,
   and a unique `(marketplace, external_id)` key makes a retried webhook a no-op. Then it queues acceptance.
3. **Acceptance** (`orders.accept`): the marketplace-independent part (validate, reserve stock, confirm the
   order back to the marketplace's API) and an `OrderAccepted` event for everything downstream (warehouse,
   invoicing, notifications), each with its own queue bound to the exchange.

```php
use Plumber\RabbitMq\Jobs;
use Psr\Http\Message\ServerRequestInterface as Request;

final readonly class Webhook
{
    public function __construct(private Jobs $jobs) {}

    public function __invoke(Request $request, string $marketplace): array
    {
        $raw = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return ['queued' => $this->jobs->dispatch(
            IntakeOrder::class,
            ['marketplace' => Marketplace::from($marketplace)->value, 'raw' => $raw],
            'orders.intake',
        )];
    }
}

$app->post('/webhooks/{marketplace}', Webhook::class);
```

The complete, tested flow (fixtures `Webhook`, `IntakeOrder`, `AcceptOrder`, `Marketplace`) is in
[`packages/rabbitmq/tests/Support/Fixture/Orders`](https://github.com/plumberphp/plumber/tree/main/packages/rabbitmq/tests/Support/Fixture/Orders),
run against a real broker by `tests/Feature/RabbitMqTest.php`. Run one `Worker` process per stage queue:
`orders.intake` and `orders.accept` scale independently, and a malformed order is retried, then parked in
`orders.intake.failed` without blocking the ones behind it.

Two things the example leaves to you: **authenticate** the webhook (each marketplace signs differently: check the
signature over the raw body before queueing), and make `OrderStore::receive()` a real `INSERT` with a unique key.

## Running the tests

The feature tests need a broker and are skipped without one:

```sh
docker compose -f compose.services.yaml up -d --wait   # RabbitMQ on 127.0.0.1:55672, Redis on 56379
composer test
docker compose -f compose.services.yaml down -v
```

Set `RABBITMQ_URL` to use another broker.
