---
description: "Expected failures (a Result Err) against defects (thrown), HttpException, what the client sees, how run() handles PHP errors, and the PSR-3 logger's placeholder rule."
---

# Error handling

Plumber separates two kinds of failure:

- An **expected failure** is part of the domain: a taken email, an empty title, a missing row. Code returns it as
  a `Result` `Err`, and the caller decides the status.
- A **defect** is a bug or a broken environment. Code throws, and the app answers a generic 500.

| Failure | Handled by | Result |
| --- | --- | --- |
| Expected (not found, validation, constraint) | an `Err`, mapped by the caller | the status you chose |
| `HttpException` | `ErrorMiddleware` | its status and message, as JSON |
| Any other exception | `ErrorMiddleware` | JSON 500, logged with trace and causes |
| PHP warning or notice | `run()`'s error handler, as an `ErrorException` | JSON 500, logged |
| PHP deprecation | `run()`'s error handler | a `warning` log line, the request goes on |
| Fatal error, uncaught exception outside a request | `run()`'s handlers | a `critical` log line; a bare 500 with `display_errors` off |
| The pipeline can't be built, the emitter fails | `LastResort` | an error log line, a bare 500 |

<ArchifyDiagram name="error-routing" title="Where each kind of failure goes" :height="620" />

## Expected failures

Map each `Err` to a response where you have the request. Say `NoteStore::add()` returns a `Result` whose error is
a `NoteError` enum (`Blank`, `Taken`):

```php
$app->post('/notes', static function (Request $request, NoteStore $notes, Responder $respond) {
    $title = ((array) $request->getParsedBody())['title'] ?? null;

    return $notes->add(is_string($title) ? $title : '')->match(
        ok: static fn(array $note) => $respond->json($note, Status::Created),
        err: static fn(NoteError $e) => $respond->json(
            ['error' => $e->name],
            $e === NoteError::Blank ? Status::UnprocessableContent : Status::Conflict,
        ),
    );
});
```

A handler can't return a `Result`: `match()` it as above, or narrow it with `isOk()` and `isErr()`.

## HttpException and defects

Throw `HttpException` to answer from anywhere in the pipeline. The client gets `{"error": "<message>"}` with the
status and headers you give, so write the message for them. The status is a 4xx or 5xx, a `Status` case or the code
itself; any other code throws `InvalidArgumentException`:

```php
throw new HttpException(Status::NotFound, "Order {$id} does not exist.");
throw new HttpException(Status::Unauthorized, headers: ['www-authenticate' => 'Bearer']); // {"error":"Unauthorized"}
```

Any other exception is a 500 with the fixed message `Internal Server Error`, and its message and trace go to the
log. An app built with `debug: true` also puts the exception in the response: never on a public server. Error
responses carry none of your global middleware's headers ([Middleware](/guide/middleware#order)), and none set
with `header()` or `setcookie()`, by the failed request, the entry script or PHP itself: a half-done login never
sets its cookie. Once a handler has echoed something the headers are out, so put headers and cookies on the response
(`withHeader()`, `withAddedHeader('Set-Cookie', …)`), never through `header()`, and return output, never echo it.

## PHP errors

A warning is not an exception, so `ErrorMiddleware` never sees it. `$app->run()` installs PHP's error, exception and
shutdown handlers before the first request, and they route each kind as the table says; what `error_reporting()`
masks or `@` silences stays with PHP. The handlers are process-global: call `run()` once per process. A test that
calls `$app->handle()` installs none.

## The logger

Every failure is logged through the `LoggerInterface` bound in the container. `ErrorLogger`, the default, writes
one `[level] message` line through `error_log()` (stderr in Docker). Only the message's `{key}` placeholders are
filled from the context, as PSR-3 says, so **a context key the message doesn't name is dropped**, except
`exception`, which is appended with its trace and causes:

```php
$logger->info('note {id} created', ['id' => 7]); // [info] note 7 created
$logger->info('note created', ['id' => 7]);      // [info] note created   (id is gone)
```

For log files with rotation, or a service such as Sentry, bind any PSR-3 logger before `run()`: the PHP handlers
and the runtime take the one bound then.

```php
$app = new App(debug: false);
$app->container->instance(LoggerInterface::class, $monolog);
```

In production set `display_errors = Off` and `log_errors = On` in `php.ini`, so PHP never prints into a response.
