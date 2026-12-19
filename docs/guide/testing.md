---
description: "Test a Plumber app in process: send PSR-7 requests through $app->handle(), swap services in the container, and test a runtime with a recording emitter instead of a server."
---

# Testing

Nothing here needs a server, a socket or a mock library. Every seam is a PSR interface, so a double is a few lines
of plain PHP.

| Test | Drive it with | Double |
| --- | --- | --- |
| Endpoint, middleware, routing | `$app->handle($request)` | none, or a swapped service |
| A service your handler needs | `$app->container->instance(Id::class, $fake)` | an in-memory class implementing the interface |
| A runtime (`SapiRuntime`, your own) | `$runtime->run($app)` with `$_SERVER` set | an `EmitterInterface` that records |
| Worker safety | two `$app->handle()` calls on one app | none |

<ArchifyDiagram name="testing-seams" title="What a test drives, and what it fakes" :height="560" />

## Send a request

`App` is a PSR-15 handler: build a request, call `handle()`, assert on the response. `bootstrap.php` returns the
app, so a test requires it, as the [starter's tests](/guide/getting-started#test-it) do:

```php
$app = require __DIR__ . '/../bootstrap.php';

$request = new HttpFactory()->createServerRequest('POST', '/notes')
    ->withHeader('Authorization', 'Bearer ' . getenv('API_KEY'))
    ->withHeader('Content-Type', 'application/json')
    ->withBody(Stream::fromString('{"text":"milk"}'));

$response = $app->handle($request);

expect($response->getStatusCode())->toBe(201);
```

Requests are immutable: each `with…()` returns a new one. `handle()` runs the whole pipeline, middleware and
error rendering included, so a failure is a response with a status, not an exception.

## Swap a collaborator

The latest registration of an id wins ([Container](/guide/container#binding)). Before the first request, replace
what leaves the process (a mailer, a repository, a clock) with a small **in-memory implementation** of its
interface rather than a generated mock: it behaves like the real thing, so the test fails when the behaviour is
wrong, not when a call order changed.

```php
$app->container->instance(NoteStore::class, new MemoryNoteStore());
```

## Test a runtime

A runtime builds the request from the superglobals and sends the response through an emitter. Set the globals
yourself and replace the emitter, the one part that writes to the SAPI. All tests share one process, so restore
`$_SERVER` in `afterEach`.

```php
final class RecordingEmitter implements EmitterInterface
{
    /** @var list<ResponseInterface> */
    public array $sent = [];

    public function emit(ResponseInterface $response): void
    {
        $this->sent[] = $response;
    }
}

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/health'];
new SapiRuntime(emitter: $emitter = new RecordingEmitter())->run($app);
// $emitter->sent[0]->getStatusCode() is 200
```

To prove a runtime survives an emitter that throws, pass a recording PSR-3 logger as `run($app, $logger)` and
assert on the `critical` record `LastResort` wrote. Your app's worker safety needs no runtime:
[test for leaks](/guide/worker-mode#test-for-leaks).

## What a double can't see

`header()`, `http_response_code()` and `headers_sent()` act on the process, and in the CLI they do nothing or warn:
assert on the `ResponseInterface`. When the emitted headers are under test, run a script under `php-cgi`, read its
output, and skip, don't pass, when `php-cgi` is missing.

## Rules

- No `sleep()`, network or real clock: inject the clock or the budget.
- Expected failures are `Result` errors: assert the status and body, not an exception class.
- Assert on the response and the stored state, not on a call count.
