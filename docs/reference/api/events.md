---
description: "Every public type and signature of plumberphp/events, generated from the code."
---

# plumberphp/events API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber\Events`

### `EventDispatcher`

PSR-14 dispatcher: calls each listener in turn, synchronously, and returns the event it was given. A stoppable event is asked before every listener, the first included; a listener's exception propagates to the caller and the remaining listeners don't run.

```php
final readonly class EventDispatcher implements \Psr\EventDispatcher\EventDispatcherInterface
{
    public function __construct(Psr\EventDispatcher\ListenerProviderInterface $listeners);
    public function dispatch(object $event): object;
}
```

### `Events`

PSR-14 events for an app. register() binds, unless the id is already bound, ListenerProviderInterface (a ListenerProvider over the app's container) and EventDispatcherInterface (an EventDispatcher over that provider); handlers and services then dispatch through an autowired EventDispatcherInterface.

```php
final class Events implements \Plumber\Contract\ExtensionInterface
{
    public function register(Plumber\App $app): void;
    public function listen(string $event, callable|array|string $listener): static;
}
```

### `ListenerProvider`

PSR-14 listeners keyed by event type: a listener registered for a class also hears its subclasses, one registered for an interface every event implementing it. Listeners run in registration order, whatever type they were registered for.

```php
final class ListenerProvider implements \Psr\EventDispatcher\ListenerProviderInterface
{
    public function __construct(?Psr\Container\ContainerInterface $container = null);
    public function listen(string $event, callable|array|string $listener): static;
    public function getListenersForEvent(object $event): iterable;
}
```
