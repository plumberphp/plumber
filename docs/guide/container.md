# Container

A small PSR-11 container with constructor autowiring. The composition root (`bootstrap.php` in the
example) is the only place that names concrete classes; everything else asks for interfaces.

```php
$container = new Container();

// Shared: built once, on first get().
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(new Sqlite('/var/lib/app/app.db')));

// Built anew on every get().
$container->factory(ReportBuilder::class, static fn(Container $c): ReportBuilder => new ReportBuilder($c->get(ClockInterface::class)));

// An existing value.
$container->instance('config.page_size', 50);

// Choose an implementation at boot.
$container->set(UserRepositoryInterface::class, static fn(Container $c): UserRepositoryInterface => match (getenv('USER_STORAGE')) {
    'memory' => new InMemoryUserRepository(),
    default => $c->make(PdoUserRepository::class), // autowired: its DatabaseInterface comes from the binding above
});
```

| Method | Meaning |
|---|---|
| `set($id, $factory)` | shared service, factory runs once |
| `factory($id, $factory)` | new instance per `get()` |
| `instance($id, $value)` | a ready value |
| `has($id)` | registered, or a class that can be autowired |
| `get($id)` | PSR-11 lookup; unregistered concrete classes are autowired fresh |
| `make(Foo::class)` | `get()` typed as `Foo` for static analysis |

**Autowiring** builds a concrete class from its constructor: class and interface parameters come from
the container, others use their default value. Interfaces, abstract classes and enums need a binding.
A nullable class parameter without a default (`?AuthorizerInterface $auth`) still needs one: a missing
binding is an error, not a silent `null`; write `= null` to make the dependency optional. Circular
dependencies are reported with the full chain.

::: warning Worker mode
`set()` services live as long as the worker. Never register per-request state as shared; put it on the
request instead.
:::
