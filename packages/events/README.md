# plumberphp/events

PSR-14 events for [Plumber PHP](https://plumberphp.dev): a listener provider that resolves class listeners
from the container on dispatch, and a synchronous dispatcher.

```sh
composer require plumberphp/events
```

```php
use Plumber\Events\Events;

$app->extend($events = new Events());
$events->listen(UserRegistered::class, SendWelcomeEmail::class);
```

Documentation: [Plumber PHP → Events](https://plumberphp.dev/events/). Agent skill: `skills/plumber-events`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/events`).
Issues and pull requests go there.
