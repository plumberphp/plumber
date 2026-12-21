# plumberphp/events

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/events)](https://packagist.org/packages/plumberphp/events)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/events)](https://packagist.org/packages/plumberphp/events/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/events/php)](https://packagist.org/packages/plumberphp/events)
[![License](https://img.shields.io/packagist/l/plumberphp/events)](LICENSE)

PSR-14 events for [Plumber PHP](https://plumberphp.dev). An event is an object that says something happened,
a listener is a callable that reacts to it, and the dispatcher runs every listener registered for the event,
in registration order, synchronously. Class listeners (an invokable class or `[class, method]`) are resolved
from the container on every dispatch.

```sh
composer require plumberphp/events
```

It needs PHP 8.5 and `plumberphp/core`.

```php
use Plumber\Events\Events;
use Psr\EventDispatcher\EventDispatcherInterface as Dispatcher;

final readonly class UserRegistered
{
    public function __construct(public int $id, public string $email) {}
}

$app->extend(new Events()->listen(UserRegistered::class, SendWelcomeEmail::class));

$app->post('/users', static function (Dispatcher $dispatcher): array {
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
