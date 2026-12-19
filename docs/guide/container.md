---
description: "The PSR-11 container: bind services with set, factory and instance, what autowiring does and the errors it raises, how extensions register defaults with fallback, and what App binds."
---

# Container

The container builds your objects and hands them out by id: usually a class or interface name. A **binding** says
what to build for an id, and **autowiring** builds a class with no binding from its constructor's types.
`bootstrap.php` is the composition root: the one file that creates the container and binds interfaces to concrete
classes. Everything else asks for interfaces. Step through one as it grows:

<MagicMove set="container" label="Growing a composition root" />

## Binding

```php
$container = new Container();

$container->set(DatabaseInterface::class,                  // shared: built once, on first get()
    static fn(): DatabaseInterface => new Database(Sqlite::fromEnvironment()));
$container->factory(ReportBuilder::class,                  // built anew on every get()
    static fn(Container $c): ReportBuilder => new ReportBuilder($c->make(Clock::class)));
$container->instance('config.page_size', 50);              // a ready value, under any string id
```

| Method | Meaning |
|---|---|
| `set($id, $factory)` | shared service: the factory runs once |
| `factory($id, $factory)` | a new instance per `get()` |
| `bind($id, $target)` | answers `$id` with what `$target` resolves to, with the target's lifetime |
| `share($class)` | an autowired class, built once like `set()` |
| `fallback([$id => $factory])` | like `set()`, but only for ids with no binding yet |

The latest registration of an id wins and drops a value already built for it: a test can load the real bootstrap
and replace what it needs (the last step above). Replace before anything is resolved.

`fallback()` is how an [extension](/guide/packages) registers its defaults. Bind your own **before**
`$app->extend()` and the default never replaces it:

```php
$container->set(Clock::class, static fn(): Clock => new FixedClock());
$container->fallback([
    Clock::class => static fn(): Clock => new SystemClock(),           // ignored: Clock is bound
    Transport::class => static fn(): Transport => new SmtpTransport(), // bound: nothing had Transport
]);
```

## What autowiring does

<ArchifyDiagram name="container-resolve" title="How Container::get() resolves an id" :height="640" />

A concrete class is built from its constructor, one parameter at a time. A class or interface parameter gets its
binding, **then** its default value, **then** an autowired instance; any other parameter uses its default value.
Interfaces, abstract classes and enums need a binding. A nullable class parameter without a default still needs
one: a missing binding is an error, not a silent `null`. Write `= null` to make the dependency optional.

```php
final readonly class Mailer
{
    public function __construct(
        private Transport $transport,               // an interface: needs a binding
        private ?LoggerInterface $logger = null,    // the binding if there is one, else null
        private string $from = 'noreply@example.com', // not a class: the default
        private DateTimeZone $zone = new DateTimeZone('UTC'), // default beats autowiring, a binding beats both
    ) {}
}
```

A wiring mistake is a defect: `NotFoundException` for an unknown id, `ContainerException` for an unbound interface
parameter (`Cannot autowire Mailer::__construct(): parameter $transport (Transport) has no binding…`), a
parameter nothing can fill, or a loop. Read the message and fix the binding; in a request it is a 500.

## Handlers and the container

Controllers are built through the container and handler parameters are filled per call:
[Handlers](/guide/handlers) has the rules. There is no `Container::getInstance()`: a service is always one
constructor or handler parameter away. Don't inject the container to pull services out of it later, because the
constructor then stops saying what a class needs. To pick an implementation by configuration, use a `match` in
the binding (step 3 above).

## What `App` registers

`new App($container)` binds `App`, `Router` and `RouterInterface` to the app's own objects: leave those ids
alone. It also registers defaults, each only if the id isn't bound yet, for `LoggerInterface` (an `ErrorLogger`
that writes through `error_log()`) and the six PSR-17 factory interfaces (one `HttpFactory`). Replace them before
the first request: the app builds its error handling from the logger then, and keeps it.

## Lifetimes and worker mode

In [worker mode](/guide/worker-mode) the container is built once. What you `set()` or `instance()` lives as long
as the worker, so it must not hold request data. What `factory()` or autowiring builds lives for one `get()`.
Configuration and collaborators are fine in a shared service; making the class `readonly` lets the compiler
reject a property that changes.
