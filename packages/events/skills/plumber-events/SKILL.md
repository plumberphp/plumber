---
name: plumber-events
description: Adds PSR-14 events to a Plumber PHP app with plumberphp/events. Use when registering the Events extension or listeners in bootstrap.php, dispatching an event from a use case or handler, writing a listener, or keeping side effects (emails, audit entries, cache purges) out of the code that causes them.
metadata:
  author: Nandor Dudas
  version: '2026.12.09'
---

# plumber-events

An **event** is a plain object that says something happened (`UserRegistered`). A **listener** is code that
reacts to it (send an email, write an audit entry). The code that causes the event dispatches it and knows
nothing about the listeners, so a side effect is added without touching the use case.

Dispatching is synchronous: `dispatch()` returns after every listener has run, inside the same request.

`composer require plumberphp/events`. Namespace `Plumber\Events`. Guide: https://plumberphp.dev/events/

## 1. Register the extension and the listeners

In `bootstrap.php`, after creating the `App`:

```php
use Plumber\Events\Events;

$app->extend($events = new Events());
$events->listen(UserRegistered::class, SendWelcomeEmail::class);
```

`extend()` binds `EventDispatcherInterface` (and a `ListenerProviderInterface` it reads from) in the container,
unless you bound your own first. `listen()` before `extend()` throws a `LogicException`.

## 2. Write the event and the listener

```php
final readonly class UserRegistered
{
    public function __construct(public int $id, public string $email) {}
}

final readonly class SendWelcomeEmail
{
    public function __construct(private MailerInterface $mailer) {} // injected by the container

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->email, 'Welcome!');
    }
}
```

An event carries data, not behaviour. A listener takes the event as its one parameter.

## 3. Dispatch from the use case

Ask for `Psr\EventDispatcher\EventDispatcherInterface` in the constructor, and dispatch after the work is
stored:

```php
final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
        private EventDispatcherInterface $events,
    ) {}

    /** @param array<array-key, mixed> $input */
    public function __invoke(array $input): Result // Result<User, InvalidInput|EmailTaken>
    {
        return NewUser::fromInput($input)                  // Result<NewUser, InvalidInput>
            ->andThen($this->users->add(...))              // Result<User, EmailTaken>
            ->inspect(fn(User $user) => $this->events->dispatch(new UserRegistered($user->id, $user->email)));
    }
}
```

`inspect()` runs only for an `Ok`, so a failed registration announces nothing.

## What a listener can be

| Written as | Resolved |
| --- | --- |
| a closure or any callable | used as it is |
| `SendWelcomeEmail::class` (an invokable class) | from the container on every dispatch |
| `[Audit::class, 'onRegistered']` | the class from the container on every dispatch; a `static` method is called without an instance |

A listener that is not a callable, an invokable class or a `[class, method]` pair fails at `listen()` with an
`InvalidArgumentException` (`listen(UserRegistered::class, 'nofn')`), as does an event class that cannot be
autoloaded. A class the container cannot build (a constructor taking `string $key`) passes `listen()` and
throws a `ContainerException` at the first `dispatch()`: dispatch each event once in a test.

## Which listeners hear an event

- A listener registered for a class hears that class and its subclasses. Registered for an interface, it hears
  every event implementing it:

  ```php
  interface Auditable {}

  final readonly class InvoicePaid implements Auditable {}

  $events->listen(Auditable::class, static fn(Auditable $e) => error_log($e::class)); // hears InvoicePaid
  ```

- Listeners run in registration order, whatever type they were registered for.
- An event implementing `StoppableEventInterface` is asked `isPropagationStopped()` before every listener, so a
  listener that stops it ends the chain. `dispatch()` returns the event it was given: read what listeners set
  on it from the return value.

  ```php
  final class Quote implements StoppableEventInterface
  {
      public int $cents = 100;
      public bool $stopped = false;

      public function isPropagationStopped(): bool { return $this->stopped; }
  }

  $events->listen(Quote::class, static function (Quote $q): void { $q->cents += 50; });
  $events->listen(Quote::class, static function (Quote $q): void { $q->stopped = true; });
  $events->listen(Quote::class, static function (Quote $q): void { $q->cents = 0; }); // never runs

  $quote = $dispatcher->dispatch(new Quote());
  $quote->cents; // 150
  ```

## When a listener fails

A listener's exception propagates out of `dispatch()` and the listeners after it do not run. If the data is
already stored, the client sees a 500 for a request that did its work. When the side effect is optional, catch
around `dispatch()`:

```php
try {
    $this->events->dispatch(new UserRegistered($user->id, $user->email));
} catch (Throwable $e) {
    $this->logger->warning('Welcome email failed for user {id}.', ['id' => $user->id, 'exception' => $e]);
}
```

If the side effect must not be lost (an invoice, a payment), do not rely on a synchronous listener: write it to
the database in the same transaction instead.

## Test a use case that dispatches

The provider is in the container: add a closure listener to it and assert on what it saw.

```php
use Plumber\Events\ListenerProvider;
use Psr\EventDispatcher\ListenerProviderInterface;

$app = require __DIR__ . '/../bootstrap.php';

$provider = $app->container->get(ListenerProviderInterface::class);
assert($provider instanceof ListenerProvider); // the one `Events` registered

$seen = [];
$provider->listen(UserRegistered::class, function (UserRegistered $e) use (&$seen): void { $seen[] = $e->id; });

$app->container->make(RegisterUser::class)(['name' => 'Ada', 'email' => 'ada@example.com']);

expect($seen)->toBe([1]);
```

A failed registration dispatches nothing: the same call with a taken email leaves `$seen` as it was.

To check a side effect instead, bind a fake before the use case runs: the real listener runs and is built with it.

```php
$mailer = new FakeMailer();
$app->container->set(MailerInterface::class, static fn(): MailerInterface => $mailer);
// after the use case runs: expect($mailer->sent)->toBe([['ada@example.com', 'Welcome!']]);
```

## Worker mode

Register listeners in `bootstrap.php`, once. The provider keeps the listeners it found for each event class
until the next `listen()`, so a `listen()` inside a handler grows the list on every request and never shrinks it. Events of an anonymous
class skip that cache (each instance is its own class), so each dispatch collects their listeners again.

A class listener the container autowires is built fresh on each dispatch, so it holds no state between requests.
One you bind with `$container->set()` is shared by every request like any service: keep configuration and
collaborators on it, never request data. A closure or callable listener is held for the provider's lifetime, so
anything it captures (`use (...)` or `$this`) also lives across requests: capture configuration and services,
never request data.

## Other providers

With your own PSR-14 provider bound to `ListenerProviderInterface`, register listeners on it: `Events::listen()`
throws a `LogicException`. Standalone, without an `App` (only callables work, there is no container for class
names):

```php
$dispatcher = new EventDispatcher($provider = new ListenerProvider());
$provider->listen(UserRegistered::class, static fn(UserRegistered $e) => print "registered {$e->id}\n");
```
