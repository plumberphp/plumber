---
description: "plumberphp/events: PSR-14 events with listeners by class, interface or callable, registration order, stoppable events."
---

# Events

Events are plain PSR-14: an event is any object, a listener any callable taking it. Use them to keep
side effects (a welcome email, an audit entry, a cache purge) out of the code that causes them. They are
synchronous: `dispatch()` returns once every listener has run.

```sh
composer require plumberphp/events
```

```php
use Plumber\Events\Events;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class UserRegistered
{
    public function __construct(public int $id, public string $email) {}
}

$app->extend($events = new Events());

$events->listen(UserRegistered::class, SendWelcomeEmail::class);       // invokable class, from the container
$events->listen(UserRegistered::class, [AuditTrail::class, 'record']); // [class, method], from the container
$events->listen(UserRegistered::class, static function (UserRegistered $event): void {
    // a closure, or any other callable
});

$app->post('/users', static function (EventDispatcherInterface $dispatcher, UserRepository $users): array {
    $user = $users->create(/* ... */);
    $dispatcher->dispatch(new UserRegistered($user->id, $user->email));

    return ['id' => $user->id];
});
```

`$app->extend(new Events())` binds the PSR-14 `Psr\EventDispatcher\EventDispatcherInterface` (an `EventDispatcher`) and
`Psr\EventDispatcher\ListenerProviderInterface` (a `ListenerProvider`) unless the container already has them, so
handlers and services get the dispatcher by autowiring. Without the extension, nothing is bound.

## Listeners

| Registered for | Hears |
|---|---|
| a class | that class and its subclasses |
| an interface | every event implementing it |

Listeners run in **registration order**, whatever type they were registered for. A class listener
(`SendWelcomeEmail::class`, `[AuditTrail::class, 'record']`) is resolved from the container **on every
dispatch**, so it costs nothing until its event happens, and the container decides whether it is
shared (`set()`) or built fresh (autowired). A `[class, method]` pair naming a **static** method is an
ordinary callable: it is called as it is, without the container.

An unknown event type, or a listener that is not a callable, a class name or a `[class, method]` pair,
fails at `listen()`; so does a bare class name that does not exist. The class of a `[class, method]` pair
is an id for the container, so it is not looked up until dispatch (it can be a service id or an interface
you bound with `set()`). A class the container cannot build fails there with its `NotFoundException`, one
without a public listener method (`__invoke()` for a bare class name) with a `LogicException` that names
the method.

## Stopping propagation

An event implementing `StoppableEventInterface` is asked before **every** listener, the first
included; once it answers `true`, the remaining listeners are skipped:

```php
use Psr\EventDispatcher\StoppableEventInterface;

final class OrderPlaced implements StoppableEventInterface
{
    private bool $handled = false;

    public function handled(): void { $this->handled = true; }

    #[\Override]
    public function isPropagationStopped(): bool { return $this->handled; }
}
```

`dispatch()` returns the event it was given, so `$order = $dispatcher->dispatch(new OrderPlaced())` hands the
caller whatever the listeners set on it.

## Failures

A listener's exception propagates out of `dispatch()` and the remaining listeners don't run. In a
handler, `ErrorMiddleware` turns it into a logged 500 like any other failure; catch it around
`dispatch()` if a failing side effect must not fail the request.

## Cost and worker mode

The listeners of each event class are collected on its first dispatch and kept until the next
`listen()`, so a dispatch nobody listens to is one array lookup and a closure listener is a direct call.
A dispatch walks the listeners it started with: one registered from inside a listener first runs in the next
dispatch.
A class listener adds a container lookup to every dispatch: cheap for a shared service (`set()`), a
full autowire for any other class. Register listeners at boot; in worker mode the provider then lives
as long as the worker, and so does every listener you registered as an object or a shared service, so
keep per-request state in the event, not in the listener.

`ListenerProvider` and `EventDispatcher` work on their own too:
`new EventDispatcher($provider = new ListenerProvider($container))`, then `$provider->listen()`. Without a
container only callables are accepted.

With any other PSR-14 implementation, bind yours to the interfaces before `$app->extend(new Events())`.
Register listeners on your own provider then: `Events::listen()` throws a `LogicException` when
`ListenerProviderInterface` is bound to a provider that isn't Plumber's `ListenerProvider`.
