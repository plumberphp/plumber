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
`$events->listen(Event::class, $listener)`; dispatch through an injected `EventDispatcherInterface`.

- A listener is a closure, any callable, an invokable class name, or `[Class::class, 'method']`. Class
  listeners come from the container on every dispatch.
- Registered for a class: hears that class and its subclasses. For an interface: every event implementing it.
- Listeners run in registration order. `StoppableEventInterface` is asked before every listener.

Guide: https://plumberphp.dev/events/
