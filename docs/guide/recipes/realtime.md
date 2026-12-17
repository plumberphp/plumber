---
description: "Recipes: side effects as events, Server-Sent Events and WebSockets, and a realtime collection."
---

# Events and realtime

Move side effects out of the handler, and push data to clients. The snippets go in `bootstrap.php` after `$app = new App($container)`; the `use` lines and the classes the page leaves to you are listed on [Recipes](/guide/examples).

[[toc]]

## Side effects as events

Keep the welcome email out of the registration code: dispatch an event, let a listener react.

```php
use Plumber\Events\Events;

final readonly class UserRegistered
{
    public function __construct(public User $user) {}
}

final readonly class SendWelcomeEmail
{
    public function __construct(private MailerInterface $mailer) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->user->email, 'Welcome!');
    }
}

$app->extend($events = new Events());
$events->listen(UserRegistered::class, SendWelcomeEmail::class);

$app->post('/users', static function (
    Request $request,
    UserRepository $users,
    EventDispatcherInterface $dispatcher,
): array {
    $user = $users->add((array) $request->getParsedBody());
    $dispatcher->dispatch(new UserRegistered($user));

    return ['id' => $user->id];
});
```

`SendWelcomeEmail` is built by the container only when a user registers. Listeners run synchronously,
so a slow mailer slows the request; hand slow work to a queue from the listener.

A listener that throws stops the ones after it, and the exception reaches `ErrorMiddleware`: a 500. To keep
a failing side effect from failing the request, catch it around `dispatch()`; [Events](/events/#failures)
shows how.

## Server-Sent Events and WebSockets

Both live in the [example app](https://github.com/plumberphp/plumber/tree/main/examples/app).

**SSE** is a plain route that returns a streamed body: `EventController::stream()` hands
`new Response(body: new EventStream($generator))` back, and `SapiEmitter` writes each event as the generator
yields it. `EventStream` flushes the previous event before it asks the generator for the next one, so a slow
generator never holds back what is already produced. It flushes PHP's output buffer too (`ob_flush()`):
`output_buffering`, on in most images (4096 bytes in serversideup/php), would otherwise hold every event until the
stream ends, since `flush()` alone only reaches the server. The route holds its PHP worker for as long as the stream
runs, so cap it (the example stops after `?count=` events) and size the worker pool for it. Try
`curl -N localhost:8080/events`.

**WebSockets** need a process that owns sockets, which a request-per-worker runtime (php-fpm, FrankenPHP) is
not. `examples/app/bin/ws-server.php` is a dependency-free server (`stream_select()`, no extension) that serves two
formats on one port: `/json` speaks JSON in text frames, `/cbor` speaks [CBOR](https://cbor.io) in binary
frames only and closes a client that sends a text frame (1003). `php examples/app/bin/ws-client.php cbor hello`
sends one message and prints the broadcast; for the same message CBOR is about 30% smaller than JSON on the
wire. Put it behind your proxy's WebSocket upgrade, next to the HTTP app.

<ProjectTree tree="realtime" initial="examples/app/src/Realtime/WebSocket/Endpoint.php" />

## A realtime collection

A Firebase-style live list needs three things: a snapshot to start from, writes that other clients see, and a feed
of changes that resumes after a dropped connection. The example app has all three at `/live`; open it in two
windows. Nothing here is a new package, just a route, a table and a page.

::: tip Try it
```sh
cd examples/app
docker compose down -v   # first time only: MariaDB applies database/002_tasks.sql on an empty volume
docker compose up --build
```

Open `http://localhost:8080/live` in two windows, change a task in one and watch the other. To see the raw
feed, run `curl -N 'localhost:8080/api/tasks/stream?cursor=0'` in a terminal.
:::

Every write goes through `PdoTaskRepository`, which updates the row and appends a row to the `changes` table in
**one transaction**, under `DatabaseInterface::lock()`. The lock matters: an auto-increment `seq` is handed out on
insert, not on commit, so two concurrent writers could make a higher `seq` visible first and a reader past it would
never see the lower one. One writer at a time makes commit order the `seq` order.

`GET /api/tasks/stream` is an SSE route that tails that table. The cursor is `Last-Event-ID` (a reconnecting
`EventSource` sends it) or `?cursor=`; `GET /api/tasks` returns the snapshot together with the cursor to continue
from. A client that asks for a cursor the database has never reached (it was wiped), or one older than the oldest
change still kept (the log is pruned, below), gets a `reset` event and loads a
snapshot again. Each stream lives about a minute and the browser reconnects with the id of the last event, so a
worker is never tied up for long and nothing is lost in the gap. Writes are `PUT /api/tasks/{id}` with the
`rev` the client saw (0 creates): a stale one is a `409` that carries the current task.

The client is plain ES modules, no build step and no framework (`examples/app/public/live/`):

- `index.html` preloads what the first paint needs in parallel: the stylesheet, `modulepreload` for the whole
  module graph, and the snapshot request `app.js` is about to make.
- `lib/collection.js` keeps the server's copy and a map of pending edits; the view is the two merged, so an edit
  shows at once, an unreachable server just leaves it pending, and applying a change twice is harmless because
  changes are compared by revision.
- `lib/feed.js` opens one `EventSource` per browser, not per tab: a Web Lock elects the leader and a
  `BroadcastChannel` hands the changes to the other tabs. Close the leader and the next tab takes over from its
  own cursor.
- `app.js` writes the DOM once per frame, wraps it in a view transition, and closes the stream on `pagehide` so
  the page can enter the back/forward cache.

<ProjectTree tree="live" initial="examples/app/src/Http/Controller/TaskController.php" />

It holds a worker per open stream, like the SSE example above, and polls the table about five times a second.
That is the right size for a demo and a modest number of viewers; past that, put a broker (Redis, Postgres
`LISTEN`) behind the same feed or move it to the WebSocket process.

::: warning Demo: no auth
Anyone who can reach `/api/tasks` may write and delete tasks. What the example does limit, per client address:
`Throttle` on every task route (and on `/events`), `StreamThrottle` on both streams (6 opens a minute, so
about 6 held workers, not all of them), and `PdoTaskRepository` deletes `changes` rows older than the last 10,000 on
every write (a client further behind than that has to reload the snapshot). Before this goes anywhere real, put
`Authenticate` and a `RequireScope` in front of the writes, as `/v1` does.
:::

## Background jobs and shared state

When a request should only take work in and the work belongs elsewhere, queue it
([`plumberphp/rabbitmq`](/rabbitmq/)); when workers must share state, use Redis ([`plumberphp/redis`](/redis/)). The
example app's order webhook does both, off by default, switched on by two environment variables:

```php
// bootstrap.php: REDIS_URL=redis://redis:6379/0 RABBITMQ_URL=amqp://plumber:plumber@rabbitmq:5672
if ($redisUrl !== '') {
    $app->extend(new Redis($redisUrl));
}

if ($rabbitUrl !== '') {
    $app->extend(new RabbitMq($rabbitUrl, maxAttempts: 5, backoffMs: 2_000));
    $events->listen(OrderAccepted::class, EventPublisher::class); // publish accepted orders to the broker
}
```

The controller answers 202 and queues; `bin/worker.php orders.intake` and `orders.accept` run the stages, each its own
process. Without `RABBITMQ_URL` the same use case runs inside the request, so the example works with nothing else
installed. See `examples/app/src/Order` and `compose.yaml` (`--profile services`).
