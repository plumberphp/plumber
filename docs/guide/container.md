---
description: "The PSR-11 container: set, factory, instance, autowiring rules and errors, handler injection, what App registers, worker-mode pitfalls, and why there is no getInstance()."
---

# Container

The container builds your objects and hands them out by id. Four terms:

- A **service** is an object the container hands out, such as a repository or a clock.
- An **id** names a service: usually a class or interface name, sometimes a plain string.
- A **binding** says what to build for an id.
- **Autowiring** builds a class with no binding by reading the types in its constructor.

The **composition root** (`bootstrap.php` in the example) is the one file that creates the container and
binds interfaces to concrete classes. Everything else asks for interfaces. `Container` implements PSR-11
`ContainerInterface`; `new Container()` takes no arguments.

Step through a composition root as it grows, from nothing bound to a test that swaps two bindings:

<MagicMove set="container" label="Growing a composition root" />

## Registering

```php
use Plumber\Container\Container;

$container = new Container();

// Shared: built once, on first get().
$container->set(DatabaseInterface::class,
    static fn(): DatabaseInterface =>
        new Database(new Sqlite('app.db')));

// Built anew on every get().
$container->factory(ReportBuilder::class,
    static fn(Container $c): ReportBuilder =>
        new ReportBuilder($c->make(ClockInterface::class)));

// An existing value.
$container->instance('config.page_size', 50);

$container->get(DatabaseInterface::class) === $container->get(DatabaseInterface::class); // true
$container->get(ReportBuilder::class) === $container->get(ReportBuilder::class);         // false
```

| Method | Meaning |
|---|---|
| `set($id, $factory)` | shared service, factory runs once |
| `factory($id, $factory)` | new instance per `get()` |
| `bind($id, $target)` | answers `$id` with what `$target` resolves to, same lifetime as the target |
| `share($class)` | an autowired class, built once like `set()` |
| `instance($id, $value)` | a ready value |
| `fallback([$id => $value])` | ready values for the ids with no binding yet; an existing one stays |
| `has($id)` | registered, or a class that can be autowired |
| `get($id)` | PSR-11 lookup; unregistered concrete classes are autowired fresh |
| `make(Foo::class)` | `get()` typed as `Foo` for static analysis |

The latest registration of an id wins, whatever its kind, and drops a value already built for it: a test
can load the real bootstrap and replace what it needs (the last step above).

Only that id is dropped. A shared service that was already built keeps the dependencies it was built with,
so replace bindings before anything is resolved, as the test step does.

Ids are strings, so a value that isn't a class can have a name of its own; a factory reads it like any
other service:

```php
$container->instance('config.page_size', 50);
$container->set(UserListing::class,
    static fn(Container $c): UserListing => new UserListing(
        $c->make(UserRepositoryInterface::class),
        (int) $c->get('config.page_size'),
    ));
```

## Expensive services

A `set()` factory already runs on first `get()`, so a service nothing resolves costs nothing. The rarer case
is a service that *is* resolved on a hot path (injected into a shared handler) but whose construction is
expensive (a connection, a large file) and only some requests use. Return a PHP 8.4 lazy proxy from the
factory and the real object is built on first use:

```php
$container->set(ReportClient::class, static fn(): ReportClient =>
    new ReflectionClass(ReportClient::class)->newLazyProxy(
        static fn(): ReportClient => new ReportClient($url, $token),
    ));
```

`get()` returns at once with an object that is `instanceof ReportClient`; the inner factory runs when the
proxy first reads or writes a property, which any method that uses its state does. Only reach for it when a
profile shows the construction cost. Two limits: the proxy is built once and then lives as long as the
shared service does (see [Worker mode](#worker-mode)), and a constructor error (a failing connection)
no longer surfaces at `get()` but at the first use.

## How `get()` resolves

<ArchifyDiagram name="container-resolve" title="How Container::get() resolves an id" :height="640" />

Autowiring builds a concrete class from its constructor, one parameter at a time. A class or interface
parameter comes from the container, any other parameter uses its default value. Interfaces, abstract
classes and enums need a binding. A nullable class parameter without a default
(`?AuthorizerInterface $auth`) still needs one: a missing binding is an error, not a silent `null`. Write
`= null` to make the dependency optional. Variadic parameters are skipped.

```php
final readonly class Mailer
{
    public function __construct(
        // Needs a binding.
        private TransportInterface $transport,
        // A nullable builtin without a default: null.
        private ?int $retries,
        // The binding if there is one, else null. (`new App()` binds a
        // logger, so under an App this is never null.)
        private ?LoggerInterface $logger = null,
        // Not a class: the default.
        private string $from = 'noreply@example.com',
    ) {}
}
```

::: warning A class with a default is still autowired
For a class-typed parameter the container comes first, and any concrete class counts as "the container
has it". `DateTimeZone $zone = new DateTimeZone('UTC')` is not left to its default: the container tries to
build a `DateTimeZone`, which needs a string, and throws. Bind such a class with a factory, as
`bootstrap.php` does for `SystemClock`.
:::

What goes wrong, and what the exception says:

| Mistake | Exception |
|---|---|
| `get()` of an interface with no binding, or a typo in an id | `NotFoundException`: `No service registered for "Foo". If it is an interface, bind it with …` |
| `get()` of an abstract class or an enum with no binding | `ContainerException`: `Foo is not instantiable; register a binding for it.` |
| A constructor parameter that is an interface with no binding | `ContainerException`: `Cannot autowire Foo::__construct(): parameter $transport (TransportInterface) has no binding and is not instantiable.` |
| A constructor parameter nothing can fill | `ContainerException`: `Cannot autowire Foo::__construct(): parameter $key (string) is not a class and has no default value.` |
| A loop | `ContainerException`: `Circular dependency: A -> B -> A.` |
| `make(Foo::class)` returning something else | `ContainerException`: `Service "Foo" resolved to Bar.` |

Both exceptions are `LogicException`s: they are defects in the wiring, not failures to handle. Read the
message, fix the binding. Inside a request, `ErrorMiddleware` turns one into a 500.

## Handlers get services too

Controllers are built through the container, so their constructors are autowired. Handler parameters
are filled per call, in this order: the request by type, the route parameter of that name, a class or
interface the container has, the default value, then `null`.

```php
final readonly class UserController
{
    // Built through the container on every request that reaches it.
    public function __construct(
        private UserRepositoryInterface $users,
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    // The request by type, RegisterUser autowired for this call only.
    // A {id} in the path would fill an `int $id` parameter.
    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(
        ServerRequestInterface $request,
        RegisterUser $register,
    ): ResponseInterface {
        // ...
    }
}

// Closures work the same way.
$app->get('/time', static fn(ClockInterface $clock): array =>
    ['now' => $clock->now()->format(DATE_ATOM)]);
```

If no step can fill a parameter (an interface nobody bound, a `string $q` that is not in the path), the
handler throws a `LogicException` and the client gets a 500:

```
Parameter $u of {closure}() cannot be resolved. Name it after a route parameter ({u} in the path), bind
its class in the container, or give it a default value.
```

A controller is autowired on every request, unless you `set()` it: then one instance serves them all.

[Handlers and responses](/guide/handlers) has the full rules, including how route parameters are cast.

## Getting the container

There is no `Container::getInstance()`, and no need for one: everything you write is built by the
container already, so asking for a service is always one parameter away.

| Your code | How it gets services |
|---|---|
| `bootstrap.php` | holds `$container` |
| Controllers, middleware, listeners, use cases | constructor parameters |
| Route handlers, methods and closures | handler parameters |
| Code that turns class names into objects | `ContainerInterface`, see below |

A global would hide what a class needs, and tests that boot many apps in one process would have to reset
it and share it. The same goes for injecting the container to pull services out of it later:

::: code-group

```php [Avoid: service locator]
// The constructor says nothing about a mailer;
// a test has to build a container to give it one.
final readonly class SendWelcome
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    public function __invoke(UserRegistered $event): void
    {
        $mailer = $this->container->get(MailerInterface::class);
        $mailer->send($event->user->email, 'Welcome!');
    }
}
```

```php [Prefer: constructor injection]
// The constructor is the list of what it needs;
// a test passes a fake mailer.
final readonly class SendWelcome
{
    public function __construct(private MailerInterface $mailer) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->user->email, 'Welcome!');
    }
}
```

:::

What you might want the container for, and what to use instead:

| You want to… | Use |
|---|---|
| use a service only if it is bound | `?MailerInterface $mailer = null`: the binding if there is one, else `null` |
| pick an implementation by configuration | a `match` in the binding, in `bootstrap.php` (step 3 above) |
| build something expensive only when it is needed | a small factory class of your own, injected like any service |
| look inside in a test or while debugging | `$app->container->has(...)`, `$app->container->get(...)` from outside |

**When injecting the container is right:** code whose job is turning class names into objects, such as a
plugin loader or your own dispatcher. Core does the same: `LazyMiddleware` takes `ContainerInterface`
to build a middleware only when a request reaches it (and `plumberphp/events`' `ListenerProvider`, a listener only
when its event is dispatched). Ask for PSR-11's `ContainerInterface`, not
`Container`, so the code works with any container.

## What `App` registers

`new Container()` answers for itself under `Container` and `ContainerInterface`, unless you bind those ids to
something else. Neither the container nor the app holds a reference to itself (the container keeps the app only
weakly), so dropping the last reference to an app frees it and everything it built at once, without waiting for
PHP's cycle collector: a test suite that builds an app per test closes its connections as it goes.

`new App($container)` then binds three ids to the app's own objects, always: `App`, `Router` and
`RouterInterface`. A binding you made for one of these is overwritten, and one you make afterwards breaks
routing: leave them alone.

It also registers defaults for `LoggerInterface` (an `ErrorLogger` that writes to `error_log()`) and the six
PSR-17 factory interfaces (one shared `HttpFactory`), each only if the id isn't registered yet. Replace
those before or after `new App()`, as long as it is before the first request. The app builds its error
handling from the logger on the first request and keeps it, so a logger bound later is never used:

```php
// MyLogger is any PSR-3 logger of yours.
$container = new Container();
$container->set(LoggerInterface::class,
    static fn(): LoggerInterface => new MyLogger());

// Keeps your logger instead of its ErrorLogger.
$app = new App($container);

// Also fine: replace it after the constructor, before the first request.
$app->container->set(LoggerInterface::class,
    static fn(): LoggerInterface => new MyLogger());
```

Packages add their own bindings through `$app->extend(...)`, see [Packages](/guide/packages).

## Worker mode

In [worker mode](/guide/runtimes#worker-mode) the container is built once and serves many requests. What
you `set()` lives as long as the worker; what is autowired or bound with `factory()` is built again for
each `get()`.

| Built with | Lifetime in a worker |
|---|---|
| `set()` | the worker |
| `instance()` | the worker |
| `factory()`, or autowiring | one `get()` |

A [lazy proxy](#expensive-services) returned from `set()` is built on first use and then stays for the
worker, so use it only for stateless singletons.

So a `set()` service must not hold request data. Configuration and collaborators are fine (`RequireApiKey`
holds its key in `bootstrap.php`), and making the class `readonly` lets the compiler reject a property that
changes. Two ways it goes wrong:

**Request state in a shared service.** Put it on the request instead:

```php
// Wrong: the first request's user is every later request's user.
$container->set(CurrentUser::class, static fn(): CurrentUser =>
    CurrentUser::fromToken($_SERVER['HTTP_AUTHORIZATION']));

// Right: middleware puts it on the request, the handler reads it from there.
$request = $request->withAttribute(
    CurrentUser::class,
    CurrentUser::fromToken($token),
);
```

**A shared middleware that remembers.** A middleware class listed by name is autowired per request, so its
properties start empty each time. Binding it with `set()` (for configuration, say) makes one instance
serve every request:

```php
final class Tally implements MiddlewareInterface
{
    private int $seen = 0; // grows for the life of the worker once Tally is set()

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        return $handler->handle($request->withAttribute('seen', ++$this->seen));
    }
}

// Autowired: two requests, `seen` is 1 and 1.
// $container->set(Tally::class, ...): `seen` is 1, then 2.
```

A `static` array or a cache on a shared service lasts as long as the worker too, so key it by values from
your code, not by input from the client. [Worker mode pitfalls](/frankenphp/#worker-mode-pitfalls) has the
full examples, including caches that only grow.
