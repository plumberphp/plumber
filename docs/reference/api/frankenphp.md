---
description: "Every public type and signature of plumberphp/frankenphp, generated from the code."
---

# plumberphp/frankenphp API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber\FrankenPhp`

### `FrankenPhpWorkerRuntime`

Serves requests in a loop from a FrankenPHP worker script; the app is booted once and reused.

```php
final readonly class FrankenPhpWorkerRuntime implements \Plumber\Runtime\Contract\RuntimeInterface
{
    public function __construct(
        int $maxRequests = 0,
        Plumber\Http\ServerRequestCreator $requests = new \Plumber\Http\ServerRequestCreator(),
        Plumber\Runtime\Contract\EmitterInterface $emitter = new \Plumber\Runtime\SapiEmitter(),
    );
    public function run(Psr\Http\Server\RequestHandlerInterface $handler, ?Psr\Log\LoggerInterface $logger = null): void;
}
```
