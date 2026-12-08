---
description: "Failure handling, input handling, logging, database and Docker hardening, and what is left to you."
---

# Security and failure handling

The framework was reviewed for vulnerabilities and failure modes across the kernel, the HTTP layer, the
database layer and the Docker setup. This page lists what it guarantees, and what it leaves to you or
to the proxy in front.

## Failure handling

| Failure | Outcome |
|---|---|
| any exception in a handler or middleware | `ErrorMiddleware`: JSON `{"error": …}`, status from `HttpException` or 500 |
| an unexpected exception (not `HttpException`) | logged with stack trace and causes; a deliberate `HttpException` isn't, unless it wraps a cause |
| the error rendering itself fails | a bare `500 Internal Server Error`, built without the responder, never an escaped exception |
| a failure outside the pipeline (misconfigured container, emitter) | the runtime logs it and answers 500; a worker keeps serving |
| a route constraint hitting PCRE's backtrack or JIT stack limit | a logged 500, never a silent 404 or another route's match |
| a route parameter that doesn't fit the declared type | 404 (`042`, `+1`, `-0`, `yes` don't fit an `int`/`bool`) |
| invalid UTF-8 in data sent as JSON | replaced with U+FFFD, the response still goes out |
| a lost database connection (MySQL 2006/2013/4031, SQLSTATE `08`) | the connection is dropped and the next query reconnects; only a failed prepare is retried, never an executed statement or anything inside a transaction or lock |

`APP_DEBUG=true` adds exception class, message, file, line and trace to error responses. Never enable it
where clients can reach the app.

## Input

| Input | Handling |
|---|---|
| `Host` header | taken only if `Uri` accepts it (else `SERVER_NAME`, then `localhost`); scheme, path and query are kept; port 0 is ignored |
| request target | control characters and whitespace are refused in `withRequestTarget()` |
| `$_SERVER` | non-string keys skipped; `HTTP_PROXY` ignored (httpoxy) |
| JSON bodies | at most 1 MiB (413) and 64 levels (400) by default; big integers kept as strings |
| uploads from `$_FILES` | moved only through `move_uploaded_file()` and read only if `is_uploaded_file()`; a forged temp path can't reach another file. `getClientFilename()` is the client's: never use it as a path |
| headers | names must be RFC 7230 tokens, values can't contain CR/LF |
| request path | route lookup is linear in the path's length: no backtracking blow-up for default multi-placeholder segments, no per-segment copies of a deep path |
| `HEAD` requests | routed like `GET`; the body is dropped and its size kept as `Content-Length` |
| JSON bodies, numbers | a number beyond the float range (`1e999`) is a 400, not an `INF` in your data |
| JSON bodies, memory | decoding takes far more memory than the body (a 1 MiB array of small arrays, about 60 MB); lower `maxBytes` if that's too much under your `memory_limit` |
| header names | a numeric name (`123: x`) is kept, as an int key in `getHeaders()`: cast keys before treating them as strings |
| route parameters | percent-decoded: validate `..` and `/` before using them as paths |

## Logging

`ErrorLogger` escapes control characters (`\n`, `\r`, `\0`, …) in the message, in interpolated context
values and in exception messages, so a request path or a user-supplied value can't forge a log line. Logged
exceptions include their `Caused by` chain.

## Database

Every query in the framework and the example is a prepared statement with bound parameters, with
emulated prepares off. A constraint violation is a `Result` error you handle; other SQL errors throw.
A `ConstraintViolation`'s message is the driver's and quotes the offending value; a `RowNotFound`
carries the query's parameters. Both are for logs: map them to errors of your own before answering.
The `MySql` driver refuses a `;` in the host, database or charset, and the `Postgres` driver a `;`,
whitespace, a quote or a backslash in the host or database: either would add connection parameters.
`fromEnvironment()` reports these as `Err(InvalidSetting)` naming the variable, never its value.
The drivers hold the password in a `SensitiveParameterValue`, so a dumped, logged or serialized driver
never shows it, and connect over TLS with the server certificate verified when given a CA bundle
(`DB_SSL_CA`; on PostgreSQL that alone means `verify-full`, the host name too). See the
[production checklist](/database/#production-checklist).

## Docker

See [Docker → Production](/guide/docker#production): required secrets, a read-only, capability-free
container, root-owned code, no Composer at runtime, and `TRUSTED_PROXY=off` so neighbouring containers
can't spoof client addresses. The development port binds to loopback.

## Left to you

- **TLS, HSTS, request-size limits and rate limiting**: the proxy in front.
- **Trusted hosts**: the app accepts any well-formed `Host`; restrict it at the proxy if you build
  absolute URLs from it.
- **Authentication and authorization**: middleware of your own; the example's `RequireApiKey` compares
  a bearer token with `hash_equals()`.
- **Policy decisions** in your app, such as whether registration reveals that an email is taken, and
  database grants (give the runtime user only the statements it needs).
