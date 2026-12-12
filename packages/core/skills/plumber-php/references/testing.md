# Testing a Plumber app

No server, no mock library: every seam is a PSR interface, so a double is plain PHP. Full guide:
https://plumberphp.dev/guide/testing

| Test | Drive it with | Double |
| --- | --- | --- |
| Endpoint, middleware, routing | `$app->handle($request)` | none, or a swapped service |
| A service a handler needs | `$app->container->set(Id::class, fn() => $fake)` before the first request | in-memory class implementing the interface |
| Runtime | `$runtime->run($handler)` with `$_SERVER` / `$_GET` set | `EmitterInterface` that records |
| Worker loop | `$runtime->run($handler)` | `frankenphp_handle_request()` function with a budget |
| Emitted headers | `php-cgi` child process | none |

## Recipes

Request: `new HttpFactory()->createServerRequest('GET', '/users/9')` (add `->withQueryParams([...])`; the URI's query
string is not read).

Recording emitter (replaces the only part that writes to the SAPI):

```php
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

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ping?x=1', 'HTTP_HOST' => 'example.test'];
$_GET = ['x' => '1'];
$emitter = new RecordingEmitter();
new SapiRuntime(emitter: $emitter)->run($app);
expect($emitter->sent[0]->getStatusCode())->toBe(200);
```

Restore `$_SERVER` / `$_GET` in `afterEach`: all tests share one process.

Failure path: an emitter or handler that throws must not escape `run()`. With `logger: $recordingLogger` on the
runtime, assert on its `critical` record; without one, `LastResort` writes one line via `error_log()`: read it by
pointing the `error_log` ini at a temp file, restoring it in `finally`.

Worker loop: define `frankenphp_handle_request(callable $cb): bool` (guard with `function_exists`) that runs `$cb`
while a budget lasts, then returns `false`. Reference: `packages/frankenphp/tests/Unit/FrankenPhpWorkerRuntimeTest.php`.
Worker-safety of the app itself needs no loop: `handle()` twice on one `$app`, assert the second request sees nothing
of the first.

## Rules

- Prefer an in-memory implementation of the interface to a generated mock: it fails on wrong behaviour, not on call order.
- Real `App`, router and middleware; fake only what leaves the process (mailer, HTTP client, repository).
- Assert on the response, recorded output or stored state, never on internals.
- No `sleep()`, network or real clock: inject them.
- `header()` / `http_response_code()` do nothing useful in the CLI: assert on the `ResponseInterface`; use `php-cgi`
  only when the emitted headers are the subject, and skip (not pass) when it's missing.
