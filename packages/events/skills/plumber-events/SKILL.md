---
name: plumber-events
description: Adds PSR-14 events to a Plumber PHP app with plumberphp/events. Use when registering the Events extension or listeners in bootstrap.php, dispatching an event from a use case or handler, writing a listener, or keeping side effects (emails, audit entries, cache purges) out of the code that causes them.
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-events

```php
use Plumber\Events\Events;

$app->extend($events = new Events());
$events->listen(UserRegistered::class, SendWelcomeEmail::class);
```

PSR-14, synchronous. `$app->extend($events = new Events())` at boot, then
`$events->listen(Event::class, $listener)`; dispatch through an injected
`Psr\EventDispatcher\EventDispatcherInterface` (the id the dispatcher is bound under).

- A listener is a closure, any callable, an invokable class name, or `[Class::class, 'method']`. Class
  listeners come from the container on every dispatch; a `[Class::class, 'staticMethod']` is called as it is.
  A malformed listener (or a bare class name that doesn't exist) fails at `listen()`; the class of a
  `[Class::class, 'method']` pair is a container id, checked at dispatch, where a class the container cannot
  build fails too.
- Registered for a class: hears that class and its subclasses. For an interface: every event implementing it.
- Listeners run in registration order. `StoppableEventInterface` is asked before every listener.
- `dispatch()` returns the event it was given: read what listeners set on it from the return value.
- With your own PSR-14 provider bound to `ListenerProviderInterface`, register listeners on it:
  `Events::listen()` throws a `LogicException`. Standalone:
  `new EventDispatcher($provider = new ListenerProvider($container))`; without a container only callables work.
- A listener's exception propagates out of `dispatch()` and the remaining listeners don't run; catch it around
  `dispatch()` when a failing side effect must not fail the request.

Guide: https://plumberphp.dev/events/
