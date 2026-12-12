---
description: "Test a Plumber app fast and for real: send PSR-7 requests through $app->handle(), swap services with container->set(), and test runtimes with a recording emitter instead of a server. The doubles to write, the ones not to, and the worker-mode and php-cgi cases."
---

# Testing

Nothing here needs a server, a socket or a mock library. Every seam is a PSR interface, so a double is a few lines
of plain PHP.

| Test | Drive it with | Double |
| --- | --- | --- |
| Endpoint, middleware, routing | `$app->handle($request)` | none, or a swapped service |
| A service your handler needs | `$app->container->set(Id::class, fn() => $fake)` | an in-memory class implementing the interface |
| Runtime (`SapiRuntime`, your own) | `$runtime->run($handler)` with `$_SERVER` / `$_GET` set | an `EmitterInterface` that records |
| Worker loop | `$runtime->run($handler)` | a `frankenphp_handle_request()` function with a budget |
| Headers actually sent | a `php-cgi` child process | none |

<ArchifyDiagram name="testing-seams" title="What a test drives, and what it fakes" :height="560" />

## Endpoints: no runtime at all

`App` is a PSR-15 handler. Build a request, call `handle()`, assert on the response:

```php
use Plumber\Http\Factory\HttpFactory;

$app = require __DIR__ . '/../bootstrap.php';
$response = $app->handle(new HttpFactory()->createServerRequest('GET', '/users/9'));
```

Swap a collaborator before the first request; the latest registration of an id wins (see
[Container](/guide/container)). Prefer a small **in-memory implementation** of the interface over a generated mock:
it behaves like the real thing, so the test fails when the behaviour is wrong, not when a call order changed.

## Runtimes: a recording emitter

A runtime does two things: build the request from the superglobals, emit the response. Both are injectable, so
replace only the emitter (the one part that writes to the SAPI) and set the globals yourself:

```php
use Override;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ResponseInterface;

final class RecordingEmitter implements EmitterInterface
{
    /** @var list<ResponseInterface> */
    public array $sent = [];

    #[Override]
    public function emit(ResponseInterface $response): void
    {
        $this->sent[] = $response;
    }
}

it('serves the request the globals describe', function (): void {
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping?x=1', 'HTTP_HOST' => 'example.test'];
    $_GET = ['x' => '1'];
    $app = require __DIR__ . '/../bootstrap.php';

    $emitter = new RecordingEmitter();
    new SapiRuntime(emitter: $emitter)->run($app);

    expect($emitter->sent)->toHaveCount(1)
        ->and($emitter->sent[0]->getStatusCode())->toBe(200);
});
```

Save and restore `$_SERVER` / `$_GET` in `beforeEach` / `afterEach`: all tests share one process.

Failure paths use the same double. An emitter that throws proves the runtime survives it: pass a recording PSR-3
logger and assert on what `LastResort` logged (a `critical` record). Without a logger it writes one line with
`error_log()` instead; point the `error_log` ini at a temp file to read that.

```php
$logger = new RecordingLogger(); // your PSR-3 double: keeps every record in an array

new SapiRuntime(emitter: new ThrowingEmitter(), logger: $logger)->run($app);

expect($logger->records)->not->toBeEmpty();
```

In the CLI, `LastResort`'s `http_response_code(500)` warns when an earlier test already sent a status line; a real
request has no such past, so tolerate that one warning with `set_error_handler()` around the call.

To test a handler without the app, implement `RequestHandlerInterface` inline (an anonymous class that stores the
request it got and returns `HttpFactory::createResponse()`), and assert on what the runtime handed it.

## Worker loops

`FrankenPhpWorkerRuntime` calls `frankenphp_handle_request()`, which only exists inside FrankenPHP. A test defines
a double that runs the callback while a budget lasts, then returns `false` like a stopping worker. The reference
implementation, with the budget in `$GLOBALS['plumber_frankenphp']`, is the top of
`packages/frankenphp/tests/Unit/FrankenPhpWorkerRuntimeTest.php`; guard it with `function_exists()` because a
function can't be undefined, and prefix the helpers with the package name (all suites share one process).

To test that your **app** is worker-safe, you don't need the loop: boot once, send two requests, assert the second
sees nothing of the first ([test for leaks](/frankenphp/#test-for-leaks-without-frankenphp)).

## What a double can't see

`header()`, `http_response_code()` and `headers_sent()` act on the process, and in the CLI they either do nothing
or warn. Assert on the `ResponseInterface` instead. When the **emitted** headers are the thing under test (this is
what `SapiEmitter`'s tests do), run a script under `php-cgi` and read its output; skip, don't pass, when `php-cgi`
is missing.

## Rules that keep tests fast and honest

- No `sleep()`, network or real clock: inject the clock or the budget.
- Real `App`, real router, real middleware; fake only what leaves the process (mailer, HTTP client, repository).
- One behaviour per test, named for the behaviour (`it('answers 404 for a missing user')`).
- Expected failures are `Result` errors: assert the status and the body, not that an exception class was thrown.
- Don't assert on internals (a call count on a mock); assert on the response, the recorded output, the stored state.
