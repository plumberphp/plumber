---
description: "plumberphp/events: PSR-14 events for Plumber. Register listeners by class, interface or callable, run them in registration order, stop propagation and handle a failing listener."
---

# Events

An **event** is a plain object that says something happened (`UserRegistered`); a **listener** is a callable that
reacts to it. The dispatcher calls every listener synchronously, so a slow one slows the request. This is
[PSR-14](https://www.php-fig.org/psr/psr-14/); use it to keep side effects (an email, a cache purge) out of the code
that causes them.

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

$app->extend(new Events()->listen(UserRegistered::class, SendWelcomeEmail::class));

$app->post('/users', static function (EventDispatcherInterface $dispatcher): array {
    $dispatcher->dispatch(new UserRegistered(1, 'ada@example.com'));
    return ['id' => 1];
});
```

`SendWelcomeEmail` is your class with `__invoke(UserRegistered $event)`; the container builds it. `extend()` binds
`EventDispatcherInterface` and `ListenerProviderInterface` unless the container has them. `listen()` works before and
after `extend()`; a listener the provider refuses fails at `extend()`, when the app boots.

<ArchifyDiagram name="events-dispatch" title="How an event reaches its listeners" :height="620" />

## Listener forms

`listen($event, $listener)` returns the `Events` object, so calls chain:

```php
$events->listen(UserRegistered::class, SendWelcomeEmail::class);       // invokable class
$events->listen(UserRegistered::class, [AuditTrail::class, 'record']); // [class, method]
$events->listen(UserRegistered::class, static function (UserRegistered $e): void {
    error_log("registered {$e->id}");                                   // any callable
});
```

A class listener is resolved from the container on every dispatch: a service bound with `set()` is shared, an
autowired class is built fresh. A listener for a class hears its subclasses; one for an interface hears every event
that implements it. Listeners run in registration order.

## Stopping propagation

An event that implements `StoppableEventInterface` is asked `isPropagationStopped()` before every listener; once it
answers `true`, the rest are skipped. `dispatch()` returns the event, so the caller reads the outcome from it:

```php
final class OrderPlaced implements StoppableEventInterface
{
    public ?string $rejection = null;

    public function __construct(public readonly int $cents) {}

    public function isPropagationStopped(): bool { return $this->rejection !== null; }
}

$events->listen(OrderPlaced::class, static function (OrderPlaced $o): void {
    if ($o->cents > 10_000) {
        $o->rejection = 'over the limit';
    }
});
```

## Failures

A listener that throws leaves `dispatch()`, and the listeners after it don't run; in a handler `ErrorMiddleware`
answers 500. If a failing side effect must not fail the request, catch it around `dispatch()` and log it.

`listen()` throws `InvalidArgumentException` at once for an unknown event type, a listener that isn't a callable, a
class or a `[class, method]` pair, and a class without `__invoke`. The container answers the rest at the first
dispatch: `NotFoundException` or `ContainerException` for an id it can't build, `LogicException` for a missing method.

## Worker mode

Register listeners at boot, not inside a handler: each `listen()` discards the collected listeners. A listener bound
with `set()` lives as long as the [worker](/guide/worker-mode), so anything it stores is kept across requests. Keep
per-request state in the event, which is dropped after the dispatch.

## With another PSR-14 library

`new EventDispatcher($provider = new ListenerProvider($container))` works without the app. To use another PSR-14
implementation, bind yours to `EventDispatcherInterface` and `ListenerProviderInterface` and skip `Events`: its
`listen()` throws a `LogicException` when the provider isn't Plumber's.
