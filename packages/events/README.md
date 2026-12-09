# plumberphp/events

PSR-14 events for [Plumber PHP](https://plumberphp.dev). An event is an object that says something happened,
a listener is a callable that reacts to it, and the dispatcher runs every listener registered for the event,
in registration order, synchronously. Class listeners (an invokable class or `[class, method]`) are resolved
from the container on every dispatch.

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
$events->listen(UserRegistered::class, SendWelcomeEmail::class);

$app->post('/users', static function (EventDispatcherInterface $dispatcher): array {
    $dispatcher->dispatch(new UserRegistered(1, 'ada@example.com'));

    return ['id' => 1];
});
```

`SendWelcomeEmail` is a class with `__invoke(UserRegistered $event)`. A listener can also be a closure or a
`[class, method]` pair. Register it for a class and it hears that class and its subclasses; for an interface,
every event implementing it.

Documentation: [Plumber PHP → Events](https://plumberphp.dev/events/). Agent skill: `skills/plumber-events`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/events`).
Issues and pull requests go there.
