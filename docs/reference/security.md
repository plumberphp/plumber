---
description: "What Plumber PHP guards by default (failures, hostile input, logs, database settings) and what stays your job or the proxy's."
---

# Security and failure handling

What the framework guarantees, and what it leaves to you or to the proxy. Report a vulnerability privately, as the
[security policy](https://github.com/plumberphp/plumber/security/policy) describes.

## Failure handling

A request that fails still gets an answer. `ErrorMiddleware` turns every exception into JSON, and the runtime
catches whatever escapes it.

| Failure | Outcome |
|---|---|
| an exception that is not an `HttpException` | `500 {"error":"Internal Server Error"}`; the message is logged with the trace, never sent |
| an `HttpException` | its status, message and headers, as given |
| a header set with `header()` or `setcookie()`, by the failed request, the entry script or PHP (a session cookie) | dropped from the error response unless output has started. Put headers on the response, never through `header()` |
| a failure outside the pipeline (container, emitter) | `LastResort` logs it and answers 500; a worker keeps serving |
| a fatal error, an exception that escapes your own runtime | logged as critical; a bare 500 unless output has started, which `display_errors = On` does |
| a route constraint hitting PCRE's limits | a logged 500, never a silent 404 |
| a lost database connection | dropped; the next query reconnects. Only a failed prepare is retried, never an executed statement |

`APP_DEBUG=true` adds the exception, file, line and trace to error responses: never enable it for clients.

```php
use Plumber\{App, Http\Enum\Status, Http\Exception\HttpException};

$app = new App(debug: false);
$app->get('/boom', static fn() => throw new RuntimeException('db password is hunter2'));
$app->get('/nope', static fn() => throw new HttpException(Status::NotFound, 'Note 7 not found.'));
```

`/boom` answers `500 {"error":"Internal Server Error"}` and logs the real message. `/nope` answers `404` with its
message, which is written for the client: keep secrets, SQL and identifiers out of an `HttpException`.

## Input

JSON bodies are decoded only when you register `JsonBodyParser` (`$app->middleware(JsonBodyParser::class)`).

| Input | Handling |
|---|---|
| `Host`, scheme | `Host` only if `Uri` accepts it; the scheme from `HTTPS`; `X-Forwarded-*` is ignored |
| JSON size and depth | at most 128 KiB (413) and 64 levels (400) by default; big integers stay strings; `1e999` is a 400 |
| JSON memory | decoding takes far more memory than the body: keep `maxBytes` small on public endpoints |
| JSON CPU | keys crafted to collide in PHP's hash table make decoding cost grow with the square of the body size. PHP's hashing is unseeded, so no setting prevents it: keep `maxBytes` small and rate-limit public endpoints |
| uploads | `getClientFilename()` is the client's: never a path |
| headers | names must be RFC 7230 tokens; values can't hold CR or LF |
| route parameters | percent-decoded, `%2F` included: validate `..` and `/` before using one as a path |

`GET /files/..%2Fetc%2Fpasswd` reaches a `/files/{name}` handler as `../etc/passwd`. If `$name` becomes part of a
path, constrain the route, and anything else is a 404:

```php
$app->get('/files/{name:[A-Za-z0-9_-]+\.txt}', static fn(string $name): array => ['name' => $name]);
```

## Logging

`ErrorLogger` escapes control characters in messages, context and exception messages, so a user value can't forge
a log line.

## MCP server

[`plumber-mcp`](/mcp/) serves the app over STDIO to the agent that started it; it opens no port. It refuses an app
built without `debug: true` unless `--allow-production` is given. The check looks at the debug flag, not at where the
database points: `send_request` writes wherever the app's settings say, so run it on a development database.

Its answers mask the credentials in exception text as `***`, a URL's `user:password@` and a password key's value
(`password=`, `DB_PASSWORD=`, `"password":`): in container errors and in 5xx bodies, where a debug app puts the
exception. Traces list calls without their arguments. It recognises those shapes only: keep other secrets, such as
API keys, out of exception messages. Responses below 500 come back as the app sent them, and the app's STDERR (its
log lines, PHP's errors) is not masked: an MCP client may keep it in its logs.

## Database

Every query is a prepared statement with bound parameters. Never build SQL from request data; bind it. A column
name or a keyword can't be bound: map a client's sort key to SQL of your own, and escape `%` and `_` in a `LIKE`
search ([Sort keys and search terms](/database/query#sort-keys-and-search-terms)). A
`ConstraintViolation`'s message may quote the offending value and a `RowNotFound` carries the query's
parameters: both are for logs, so map them to an error of your own before answering ([Errors and defects](/database/query#errors-and-defects)).

The drivers refuse a `;` or NUL byte in connection settings, and `fromEnvironment()` throws an
`InvalidConfiguration` naming the variable, never its value. The password sits in a `SensitiveParameterValue`, so
a dumped driver never shows it. With a CA bundle (`DB_SSL_CA`) they verify the server certificate. Without one,
`fromEnvironment()` connects only to this machine (`localhost`, a loopback address, a PostgreSQL socket directory) and
throws for any other `DB_HOST`: MySQL would send everything in plain text, and PostgreSQL would accept any certificate
(libpq's `prefer`); libpq's `PGHOSTADDR` and `PGSERVICE` count as hosts too. `DB_SSLMODE=disable` opts out on a
network you trust, and throws next to `DB_SSL_CA`. Any other mode you set is taken as it is, even one that verifies
nothing (`prefer`, `require`). The constructors don't check: a driver built without `sslCa` (MySQL) or `sslMode` and
`sslRootCert` (PostgreSQL) connects that way to any host. See the
[production checklist](/database/#workers-and-production) and [deployment](/guide/deployment) for secrets, a
read-only container and `TRUSTED_PROXY=off`.

## Left to you

- **TLS, HSTS, rate limiting and trusted hosts**: the proxy in front. The app accepts any well-formed `Host`.
- **Request size and slow clients**: in the example images the proxy is their own Caddy. It refuses a body over
  `PHP_POST_MAX_SIZE` (1 MB) with a 413 before PHP reads it, and lets FrankenPHP add threads up to `max_threads`
  (64 on most hosts). A slow upload still holds a worker until its last byte, so an internet-facing worker pool needs
  a proxy that buffers whole requests in front ([slow clients](/guide/worker-mode#slow-clients)).
- **Authentication and authorization**: middleware of your own, such as a bearer key compared with
  `hash_equals()` ([Auth and CORS](/cookbook/auth-and-cors)).
- **Policy decisions**, such as database grants: give the runtime user only the statements it needs.
- **Queue access**: whoever can write to a queue runs any job class with any payload. Give producers and workers
  their own broker credentials ([Redis](/redis/#queue), [RabbitMQ](/rabbitmq/#jobs)).
- **Worker state**: nothing built once may hold per-request data ([worker mode](/guide/worker-mode)). A shared
  connection keeps what a request left on it: register Redis's [`ResetConnection`](/redis/#worker-mode), and `reset()`
  the database.
