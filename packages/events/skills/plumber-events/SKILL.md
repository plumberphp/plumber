---
name: plumber-events
description: Adds PSR-14 events to a Plumber PHP app with plumberphp/events. Use when registering the Events extension or listeners in bootstrap.php, dispatching an event from a use case or handler, writing a listener, or keeping side effects (emails, audit entries, cache purges) out of the code that causes them.
metadata:
  author: Nandor Dudas
  version: '2026.12.18'
---

# plumber-events

An **event** is a plain object that says something happened (`UserRegistered`); a **listener** reacts to it. The
code that causes the event dispatches it and knows nothing about the listeners. Dispatch is synchronous: `dispatch()`
returns after every listener has run, in the same request.

`composer require plumberphp/events`. Namespace `Plumber\Events`. Guide: https://plumberphp.dev/events/

## 1. Register the extension and the listeners

In `bootstrap.php`, after creating the `App`:

```php
use Plumber\Events\Events;

$app->extend(new Events()->listen(UserRegistered::class, SendWelcomeEmail::class));
```

`extend()` binds `EventDispatcherInterface` and a `ListenerProviderInterface` (with `fallback()`, so your own
binding made first wins). `listen()` works before or after `extend()`.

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

Ask for `Psr\EventDispatcher\EventDispatcherInterface` and dispatch after the work is stored:

```php
final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
        private EventDispatcherInterface $events,
    ) {}

    public function __invoke(NewUser $user): Result // Result<User, EmailTaken>
    {
        return $this->users->add($user)                    // Result<User, EmailTaken>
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
`InvalidArgumentException`, as does an unloadable event class. A class the container cannot build (a constructor
taking `string $key`) passes `listen()` and throws a `ContainerException` at the first `dispatch()`: dispatch each
event once in a test.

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
  listener that stops it ends the chain. `dispatch()` returns the event it was given: read what listeners set on it
  from the return value.

## When a listener fails

A listener's exception propagates out of `dispatch()` and the listeners after it do not run; if the data is already
stored, the client sees a 500 for work that was done. For an optional side effect, catch around `dispatch()`
(`catch (Throwable $e)`, then `$this->logger->warning(…, ['exception' => $e])`). For one that must not be lost
(an invoice, a payment), don't use a synchronous listener: write it to the database in the same transaction.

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

NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])
    ->andThen($app->container->make(RegisterUser::class));

expect($seen)->toBe([1]);
```

A failed registration dispatches nothing: the same call with a taken email leaves `$seen` as it was.

To check a side effect, bind a fake (`$app->container->set(MailerInterface::class, fn() => $mailer)`) before the use case runs.

## Worker mode

Register listeners in `bootstrap.php`, once: the provider caches the listeners found per event class until the next
`listen()`, so a `listen()` inside a handler grows the list on every request. A class listener the container
autowires is built fresh on each dispatch; one bound with `set()` is shared, like any service. A closure or callable
listener lives as long as the provider, with everything it captures (`use (...)`, `$this`): capture configuration
and services, never request data.

## Other providers

With your own PSR-14 provider bound to `ListenerProviderInterface`, register listeners on it: `Events::listen()`
throws `LogicException`. Standalone, without an `App` (callables only, there is no container):

```php
$dispatcher = new EventDispatcher($provider = new ListenerProvider());
$provider->listen(UserRegistered::class, static fn(UserRegistered $e) => print "registered {$e->id}\n");
```
