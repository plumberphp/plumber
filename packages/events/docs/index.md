---
description: "plumberphp/events: PSR-14 events. Register listeners by class, interface or callable, run them in registration order, stop propagation, and keep worker-mode state out of listeners."
---

# Events

An **event** is a plain object that says something happened (`UserRegistered`). A **listener** is a callable
that reacts to it (send a welcome email). A **dispatcher** takes an event and calls every listener that
registered for it. This is [PSR-14](https://www.php-fig.org/psr/psr-14/); `plumberphp/events` is a small
implementation of it for Plumber.

Use events to keep side effects (an email, an audit entry, a cache purge) out of the code that causes them.
The registration handler only dispatches `UserRegistered`; it does not know who listens.

Dispatching is synchronous: `dispatch()` returns after every listener has run, so a slow listener slows the
request.

```sh
composer require plumberphp/events
```

## Quick start

```php
use Plumber\Events\Events;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class UserRegistered
{
    public function __construct(public int $id, public string $email) {}
}

final readonly class SendWelcomeEmail
{
    public function __construct(private Mailer $mailer) {} // your own class, built by the container

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->email, 'Welcome!');
    }
}

$app->extend($events = new Events());

$events->listen(UserRegistered::class, SendWelcomeEmail::class);

$app->post('/users', static function (EventDispatcherInterface $dispatcher): array {
    // ... create the user ...
    $dispatcher->dispatch(new UserRegistered(1, 'ada@example.com'));

    return ['id' => 1];
});
```

`$app->extend(new Events())` binds two ids, unless the container already has them:

- `Psr\EventDispatcher\EventDispatcherInterface`: an `EventDispatcher`. Ask for it in a handler or service
  and the container passes it in.
- `Psr\EventDispatcher\ListenerProviderInterface`: a `ListenerProvider`, which stores the listeners.

Without the extension, nothing is bound. Call `listen()` only after `extend()`, or it throws a
`LogicException`. The snippets below reuse `$events`, and `$dispatcher` is the `EventDispatcherInterface` a
handler receives as above.

<ArchifyDiagram name="events-dispatch" title="How an event reaches its listeners" :height="620" />

## Listener forms

`listen($event, $listener)` accepts four forms and returns the `Events` object, so calls chain.

```php
// 1. An invokable class: built by the container, __invoke() is called.
$events->listen(UserRegistered::class, SendWelcomeEmail::class);

// 2. [class, method]: the class comes from the container, then the method is called.
$events->listen(UserRegistered::class, [AuditTrail::class, 'record']);

// 3. A closure or any other callable: called as it is.
$events->listen(UserRegistered::class, static function (UserRegistered $event): void {
    error_log("registered {$event->id}");
});

// 4. [class, staticMethod]: an ordinary callable, the container is not involved.
$events->listen(UserRegistered::class, [StaticAudit::class, 'record']);
```

A class listener (forms 1 and 2) is resolved from the container **on every dispatch**. Nothing is built
until its event happens. Whether you get the same object each time is up to the container: a service bound
with `set()` is shared, a class the container autowires is built fresh.

## Which events a listener hears

A listener registered for a **class** hears that class and its subclasses. A listener registered for an
**interface** hears every event that implements it. One listener can then cover unrelated events:

```php
interface Auditable
{
    public function summary(): string;
}

final readonly class UserDeleted implements Auditable
{
    public function __construct(public int $id) {}

    public function summary(): string { return "user {$this->id} deleted"; }
}

final readonly class InvoiceVoided implements Auditable
{
    public function __construct(public string $number) {}

    public function summary(): string { return "invoice {$this->number} voided"; }
}

$events->listen(Auditable::class, static function (Auditable $event) use ($audit): void {
    $audit->write($event->summary());
});

$dispatcher->dispatch(new UserDeleted(7));         // audit: "user 7 deleted"
$dispatcher->dispatch(new InvoiceVoided('INV-9')); // audit: "invoice INV-9 voided"
$dispatcher->dispatch(new UserRegistered(2, 'x@example.com')); // not Auditable: not heard
```

Listeners run in **registration order**, whatever type each was registered for. A listener for the interface
registered before a listener for the class runs first.

## Stopping propagation

An event that implements `Psr\EventDispatcher\StoppableEventInterface` is asked
`isPropagationStopped()` before **every** listener, the first included. Once it answers `true`, the
remaining listeners are skipped.

This is how a listener can veto something. `dispatch()` returns the event it was given, so the caller reads
the outcome from it:

```php
use Psr\EventDispatcher\StoppableEventInterface;

final class OrderPlaced implements StoppableEventInterface
{
    public ?string $rejection = null;

    public function __construct(public readonly int $cents) {}

    public function reject(string $reason): void { $this->rejection = $reason; }

    #[\Override]
    public function isPropagationStopped(): bool { return $this->rejection !== null; }
}

$events->listen(OrderPlaced::class, static function (OrderPlaced $order): void {
    if ($order->cents > 10_000) {
        $order->reject('over the limit');
    }
});
$events->listen(OrderPlaced::class, ReserveStock::class); // skipped once an earlier listener rejects

$order = $dispatcher->dispatch(new OrderPlaced(50_000));
$order->rejection; // 'over the limit', and ReserveStock never ran
```

## Failures

**A listener throws while dispatching.** The exception leaves `dispatch()` and the listeners after it do not
run, so put a side effect that must always happen before one that can fail. In a handler,
[`ErrorMiddleware`](/guide/architecture) logs the exception and answers a 500, like any other failure. If a
failing side effect must not fail the request, catch it around `dispatch()`:

```php
use Psr\Log\LoggerInterface;

$app->post('/users', static function (EventDispatcherInterface $dispatcher, LoggerInterface $logger): array {
    // ... create the user ...
    try {
        $dispatcher->dispatch(new UserRegistered(1, 'ada@example.com'));
    } catch (\Throwable $e) {
        $logger->error('welcome email failed', ['exception' => $e]);
    }

    return ['id' => 1]; // the user exists either way
});
```

**A listener is wrong.** `listen()` throws an `InvalidArgumentException` at once for an event type that is not
an autoloadable class or interface, for a listener that is not a callable, an existing class name or a
`[class, method]` pair, and for a class name without `__invoke`:

```php
$events->listen(UserRegistered::class, Mailer::class);
// InvalidArgumentException: Mailer is not an invokable class: add a public __invoke(object $event), ...
```

Only the container can answer the rest, so those fail at the first dispatch. The class of a `[class, method]` pair is a container id too, so it can be a service id or an interface you
bound with `set()`. The container's own exception comes out of `dispatch()` for an id it does not know
(`NotFoundException`) and for a class it cannot build (`ContainerException`); a missing or non-public method
is a `LogicException` naming the method.

## Worker mode

In a long-running worker (see [Runtimes](/guide/runtimes)) the app boots once and serves many requests.
Three rules follow.

**Register listeners at boot**, in `bootstrap.php`, not inside a handler. The listeners of each event class
are collected on its first dispatch and kept until the next `listen()`. A dispatch nobody listens to costs
one array lookup. Anonymous event classes are not cached (each instance is its own class), so every dispatch
collects their listeners again.

**A listener that is a shared service lives as long as the worker.** Anything it stores is kept across
requests:

```php
final class RecentSignups
{
    public array $emails = [];

    public function __invoke(UserRegistered $event): void
    {
        $this->emails[] = $event->email; // grows with every request, forever
    }
}

$app->container->set(RecentSignups::class, static fn() => new RecentSignups());
$events->listen(UserRegistered::class, RecentSignups::class);
```

In a worker that array grows until the worker restarts. The same goes for a closure that captures an array
by reference, or any object. Keep per-request state in the **event**, which is created per dispatch and
dropped afterwards, and a listener's own state to configuration that never changes. Register a listener with
`set()` only when it is expensive to build and holds no per-request state: an autowired class is built fresh
on every dispatch, a shared one is a single lookup.

**Do not call `listen()` while dispatching.** A dispatch walks the listeners it started with, so a listener
added from inside a listener first runs in the next dispatch. And each `listen()` discards the collected
listeners, so the next dispatch of every event collects them again. If the listener adds another listener
every time it runs, the list grows for the life of the worker.

## Without the app, or with another PSR-14 library

`ListenerProvider` and `EventDispatcher` work on their own:

```php
use Plumber\Events\EventDispatcher;
use Plumber\Events\ListenerProvider;

$dispatcher = new EventDispatcher($provider = new ListenerProvider($container));
$provider->listen(UserRegistered::class, SendWelcomeEmail::class);
```

`$container` is any PSR-11 container. Without one (`new ListenerProvider()`) only callables are accepted; a
class listener throws an `InvalidArgumentException` at `listen()`.

To use another PSR-14 implementation, bind yours to `EventDispatcherInterface` and
`ListenerProviderInterface` and register listeners on your own provider. `Events` is not needed: its
`listen()` throws a `LogicException` when `ListenerProviderInterface` is bound to a provider that is not
Plumber's `ListenerProvider`.
