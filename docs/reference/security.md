# Security and failure handling

The framework was reviewed for vulnerabilities and failure modes across the kernel, the HTTP layer, the
database layer and the Docker setup. This page lists what it guarantees, and what it leaves to you or
to the proxy in front.

## Failure handling

| Failure | Outcome |
|---|---|
| any exception in a handler or middleware | `ErrorMiddleware`: JSON `{"error": …}`, status from `HttpException` or 500 |
| an unexpected exception (not `HttpException`) | logged with stack trace and causes; a deliberate `HttpException` isn't, unless it wraps a cause |
| the error rendering itself fails | a bare `500 Internal Server Error`, never an escaped exception |
| a failure outside the pipeline (misconfigured container, emitter) | the runtime logs it and answers 500; a worker keeps serving |
| a route constraint hitting PCRE's backtrack or JIT stack limit | a logged 500, never a silent 404 or another route's match |
| a route parameter that doesn't fit the declared type | 404 (`042`, `+1`, `-0`, `yes` don't fit an `int`/`bool`) |
| invalid UTF-8 in data sent as JSON | replaced with U+FFFD, the response still goes out |
| MySQL "server has gone away" outside a transaction | one reconnect and retry; inside a transaction, the error propagates |

`APP_DEBUG=true` adds exception class, message, file, line and trace to error responses. Never enable it
where clients can reach the app.

## Input

| Input | Handling |
|---|---|
| `Host` header | taken only if `Uri` accepts it (else `SERVER_NAME`, then `localhost`); scheme, path and query are kept; port 0 is ignored |
| request target | control characters and whitespace are refused in `withRequestTarget()` |
| `$_SERVER` | non-string keys skipped; `HTTP_PROXY` ignored (httpoxy) |
| JSON bodies | at most 1 MiB (413) and 64 levels (400) by default; big integers kept as strings |
| uploads from `$_FILES` | moved only through `move_uploaded_file()`; a forged temp path can't move another file |
| headers | names must be RFC 7230 tokens, values can't contain CR/LF |
| route parameters | percent-decoded: validate `..` and `/` before using them as paths |

## Logging

`ErrorLogger` escapes control characters (`\n`, `\r`, `\0`, …) in interpolated context values and in
exception messages, so a request path or a user-supplied value can't forge a log line. Logged
exceptions include their `Caused by` chain.

## Database

Every query in the framework and the example is a prepared statement with bound parameters, with
emulated prepares off. A constraint violation is a `Result` error you handle; other SQL errors throw.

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
