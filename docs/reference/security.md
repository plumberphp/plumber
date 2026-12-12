---
description: "What Plumber PHP does when a request or a dependency fails, how it treats hostile input, logs and database settings, with runnable examples, and what is left to you or the proxy."
---

# Security and failure handling

This page lists what the framework guarantees and what it leaves to you or to the proxy in front of it. The
examples run in the test suite.

## Failure handling

A request that fails still gets an answer. `ErrorMiddleware`, outside every middleware but the optional
[outer middleware](/guide/middleware#failures-skip-the-way-back), turns every exception into JSON, and the
runtime catches whatever escapes it.

| Failure | Outcome |
|---|---|
| any exception in a handler or middleware | `ErrorMiddleware`: JSON `{"error": …}`, status from `HttpException` or 500 |
| an exception that is not an `HttpException` | `500 {"error":"Internal Server Error"}`; the real message is logged with the stack trace and the `Caused by` chain, never sent |
| an `HttpException` | its status, message and headers, sent as given. Logged only when its status is 500 or above and it wraps a cause |
| the error rendering itself fails | a bare `500` with a plain-text body `Internal Server Error`, built without the responder; the rendering failure and the original exception go to `error_log` |
| a failure outside the pipeline (a misconfigured container, an outer middleware, the emitter) | `LastResort` logs it to `error_log` and answers 500 if no headers went out; a worker keeps serving |
| a route constraint hitting PCRE's backtrack or JIT stack limit | a logged 500, never a silent 404 or another route's match |
| a route parameter that doesn't fit the declared type | 404 (`042`, `+1`, `-0` don't fit an `int`; `yes` doesn't fit a `bool`) |
| a method that isn't one of the known HTTP methods | 501 |
| a known path with the wrong method | 405 with an `Allow` header |
| invalid UTF-8 in data sent as JSON | replaced with U+FFFD, the response still goes out |
| a lost database connection (MySQL 2006/2013/4031, SQLSTATE `08`) | the connection is dropped and the next query reconnects; only a failed prepare is retried, never an executed statement or anything inside a transaction or lock |

`APP_DEBUG=true` adds exception class, message, file, line and trace to error responses. Never enable it where
clients can reach the app.

### What a client sees

```php
use Plumber\App;
use Plumber\Http\Exception\HttpException;

$app = new App(debug: false);
$app->get('/boom', static function (): never {
    throw new RuntimeException('db password is hunter2');
});
$app->get('/nope', static function (): never {
    throw new HttpException(404, 'Note 7 not found.');
});
```

```text
GET /boom -> 500 {"error":"Internal Server Error"}
GET /nope -> 404 {"error":"Note 7 not found."}
```

The log line for `/boom` is `[error] GET /boom failed: db password is hunter2`, followed by the trace. An
`HttpException`'s message is written for the client, so keep secrets, SQL and identifiers out of it. With
`debug: true` the `/boom` answer also holds `exception.message` (`db password is hunter2`), `file`, `line` and
`trace`.

## Input

JSON bodies are only decoded when you register `JsonBodyParser` (`$app->middleware(JsonBodyParser::class)`).
Without it, `getParsedBody()` is empty for a JSON request.

| Input | Handling |
|---|---|
| `Host` header | taken only if `Uri` accepts it (else `SERVER_NAME`, then `localhost`); a port of 0 or above 65535 is dropped |
| scheme | `https` when the server sets `HTTPS` to anything but empty or `off`, else `http`; never from `X-Forwarded-Proto` |
| request target | control characters and whitespace are refused in `withRequestTarget()` |
| `$_SERVER` | non-string keys skipped; `HTTP_PROXY` ignored (httpoxy) |
| JSON bodies, size and depth | at most 128 KiB (413) and 64 levels (400) by default; big integers kept as strings |
| JSON bodies, numbers | a number beyond the float range (`1e999`) is a 400, not an `INF` in your data |
| JSON bodies, memory | decoding takes far more memory than the body (about 60 times the body for an array of small arrays); lower `maxBytes` if that's too much under your `memory_limit` |
| JSON bodies, hash collisions | PHP array hashing is unseeded, so object keys chosen to collide make decoding quadratic in the body size: about 45 ms of CPU for a 128 KiB body, 2.5 s for 1 MiB (PHP 8.5). Keep `maxBytes` small on public endpoints and set `max_execution_time` or a request timeout |
| uploads from `$_FILES` | moved only through `move_uploaded_file()` and read only if `is_uploaded_file()`; a forged temp path can't reach another file. `getClientFilename()` is the client's: never use it as a path |
| headers | names must be RFC 7230 tokens; values can't contain control characters other than tab (so no CR/LF). From `$_SERVER`, invalid headers are dropped rather than thrown |
| header names | a numeric name (`123: x`) is kept, as an int key in `getHeaders()`: cast keys before treating them as strings |
| request path | route lookup is linear in the path's length: no backtracking blow-up for default multi-placeholder segments, no per-segment copies of a deep path |
| `HEAD` requests | routed like `GET`; the body is dropped and its size kept as `Content-Length` |
| route parameters | percent-decoded, `%2F` included: validate `..` and `/` before using them as paths |

### Examples

Bad JSON is the client's mistake, so it is a `4xx` and nothing is logged:

```php
use Plumber\Middleware\JsonBodyParser;
use Psr\Http\Message\ServerRequestInterface;

$app->middleware(JsonBodyParser::class);
$app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());
```

```text
POST /echo  {"a":                       -> 400 {"error":"Malformed or too deeply nested JSON request body."}
POST /echo  {"a":1e999}                 -> 400 {"error":"The JSON request body holds a number out of range."}
POST /echo  (1 MiB of spaces, then {})  -> 413 {"error":"The request body is too large."}
POST /echo  {"id":12345678901234567890} -> 200 {"id":"12345678901234567890"}
```

A route parameter is decoded before your handler sees it:

```php
$app->get('/files/{name}', static fn(string $name): array => ['name' => $name]);
```

```text
GET /files/..%2Fetc%2Fpasswd -> 200 {"name":"../etc/passwd"}
```

If `$name` becomes part of a path, accept only what you expect. A constraint on the route turns anything else into
a `404`:

```php
$app->get('/files/{name:[A-Za-z0-9_-]+\.txt}', static fn(string $name): array => ['name' => $name]);
```

## Logging

`ErrorLogger` escapes control characters (`\n`, `\r`, `\0`, …) in the message, in interpolated context values and
in exception messages, so a request path or a user-supplied value can't forge a log line. Logged exceptions
include their `Caused by` chain.

```php
use Plumber\Log\ErrorLogger;

(new ErrorLogger())->warning('login failed for {user}', ['user' => "bob\n[error] admin logged in"]);
```

```text
[warning] login failed for bob\n[error] admin logged in
```

One call, one line. The file path and the stack trace of an exception are printed as they are: they come from
your code, not from the client.

## Database

Every query in the framework and the example is a prepared statement with bound parameters, with emulated
prepares off. Never build SQL from request data; bind it:

```php
// :email is bound: it never becomes part of the SQL.
$result = $db->execute(
    <<<'SQL'
        INSERT INTO
          users (email)
        VALUES
          (:email)
        SQL,
    ['email' => $email],
);
```

`execute()` returns a `Result`: a constraint violation is an `Err` you handle, other SQL errors throw. A
`ConstraintViolation`'s message is the driver's and, on MySQL, quotes the offending value
(`Duplicate entry 'a@b.c' for key 'users.email'`); a `RowNotFound` carries the query's parameters. Both are for
logs: map them to an error of your own before answering, as the
[repository](/database/errors#a-repository) does with `EmailTaken` and `UserNotFound`.

Connection settings are checked too. The `MySql` driver refuses a `;` or a NUL byte in the host, database or
charset, and the `Postgres` driver a `;`, whitespace, a quote, a backslash or a NUL byte in the host, database or
CA path: any of them would add connection parameters or cut the DSN short. `fromEnvironment()` reports this as
`Err(InvalidSetting)` naming the variable, never its value:

```text
DB_HOST=db;sslmode=disable -> InvalidSetting: The DB_HOST environment variable must not contain ";" or NUL bytes.
```

The drivers hold the password in a `SensitiveParameterValue`, so a dumped, logged or serialized driver never shows
it. They connect over TLS with the server certificate verified when given a CA bundle (`DB_SSL_CA`; on PostgreSQL
that alone means `verify-full`, the host name too). Without one, MySQL connects without TLS. See the
[production checklist](/database/production#production-checklist).

## Docker

See [Docker → Production](/guide/docker#production): required secrets, a read-only, capability-free container,
root-owned code, no Composer at runtime, and `TRUSTED_PROXY=off` so neighbouring containers can't spoof client
addresses. The development port binds to loopback.

## Left to you

- **TLS, HSTS, request-size limits and rate limiting**: the proxy in front. `JsonBodyParser` limits what it
  decodes; nothing limits a body you read yourself.
- **Trusted hosts**: the app accepts any well-formed `Host`; restrict it at the proxy if you build absolute URLs
  from it.
- **Authentication and authorization**: middleware of your own. The example's `RequireApiKey` compares a bearer
  token with `hash_equals()`, and an empty key disables the routes instead of opening them.
- **Policy decisions** in your app, such as whether registration reveals that an email is taken (the example
  answers `409`, so it does), and database grants: give the runtime user only the statements it needs.
- **Worker state**: nothing built once may hold per-request data; see
  [Docker → worker mode](/guide/docker#worker-mode-what-changes-for-your-code).
