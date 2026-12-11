---
description: "plumberphp/mcp: an MCP server that lets coding agents read routes, match paths, build URLs, resolve services and send requests to the running app."
---

# MCP server

[plumberphp/mcp](https://github.com/plumberphp/plumber/tree/main/packages/mcp) is an
[MCP](https://modelcontextprotocol.io) server. MCP is the protocol a coding agent (Claude Code, Cursor, Codex, VS
Code) uses to call tools that live outside the chat.

The server loads your app from `bootstrap.php` and answers from the app's own router and container. An agent that
asks it "which handler does `GET /users/42` reach?" gets what a real request would reach, not a guess from reading
source.

## Set it up

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it, and teammates are asked to approve the server on first use.

Another client takes the same `command` and `args` in its own MCP settings. Cursor's `.cursor/mcp.json`, for example:

```json
{
    "mcpServers": {
        "plumber": { "command": "php", "args": ["vendor/bin/plumber-mcp", "bootstrap.php"] }
    }
}
```

`plumber-mcp [path/to/bootstrap.php]` defaults to `bootstrap.php` in the current directory. The file must
`return` the `Plumber\App`, as [the example's](https://github.com/plumberphp/plumber/blob/main/examples/app/bootstrap.php)
does. If it does not, the server prints why on STDERR and exits with 1.

If PHP or the database is only reachable inside Docker, run the server in the running container (`app` is the
service in your `compose.yaml`; `-T` is required because the client's pipe is not a terminal):

```sh
claude mcp add --scope project plumber -- docker compose exec -T app php vendor/bin/plumber-mcp bootstrap.php
```

In an `mcpServers` file, `command` is `docker` and `args` are the words after it.

## Tools

| Tool | Input | Answers | Side effects |
| --- | --- | --- | --- |
| `app_info` | none | PHP version, bootstrap path, debug flag, route count, installed `plumberphp/*` versions | none |
| `list_routes` | optional `method`, `path` (text the pattern contains) | every route in matching order: methods, pattern, name, handler, route middleware | none |
| `match_route` | `method`, `path` | the route `METHOD /path` reaches and its parameters, or 404, or 405 with the allowed methods; the path only, no query string | none |
| `route_url` | `name`, optional `params` | a named route's URL; values are strings or integers, keys the path does not use become the query string | none |
| `resolve_service` | `id` | what the container builds for an id, or the container's error | runs the binding's factory |
| `send_request` | `method`, `uri`, optional `headers`, `body` | status, headers and body of a request sent through the app in-process | **real**: the handler runs, so a database write happens |

The examples below run against this `bootstrap.php`. Each one is the arguments an agent sends, then the answer it
gets back. Answers show the file as `/app/bootstrap.php`; yours shows where it really is.

```php
<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Middleware\JsonBodyParser;
use Psr\Http\Message\ServerRequestInterface as Request;

interface Mailer {} // nothing binds it

final class Counter
{
    public int $hits = 0;
}

$container = new Container();
$container->set(Counter::class, static fn(): Counter => new Counter());

$app = new App($container);
$app->middleware(JsonBodyParser::class);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id])->name('users.show');
$app->get('/users', static fn(Request $r): array => ['after' => $r->getQueryParams()['after'] ?? null]);
$app->post('/users', static fn(Request $r): array => (array) $r->getParsedBody());
$app->get('/hits', static fn(Counter $c): array => ['hits' => ++$c->hits]);

return $app;
```

## Find a route

`list_routes` shows the routes in the order the router tries them; the first match wins. Narrow it with `path`:

```json
{"path": "/users"}
```

```json
[
    {"methods": ["GET"], "path": "/users/{id:\\d+}", "name": "users.show",
     "handler": "Closure at /app/bootstrap.php:22", "middleware": []},
    {"methods": ["GET"], "path": "/users", "name": null,
     "handler": "Closure at /app/bootstrap.php:23", "middleware": []},
    {"methods": ["POST"], "path": "/users", "name": null,
     "handler": "Closure at /app/bootstrap.php:24", "middleware": []}
]
```

A class handler is `Class::method`; a closure is the file and line it was written on (`:22` is the `users.show`
line above).

`match_route` answers for one request. The path has no query string:

```json
{"method": "GET", "path": "/users/42"}
```

```json
{"status": 200, "route": {"methods": ["GET"], "path": "/users/{id:\\d+}", "name": "users.show",
 "handler": "Closure at /app/bootstrap.php:22", "middleware": []}, "params": {"id": "42"}}
```

`route_url` turns a route name and values into a URL. `id` fills the `{id}` placeholder; `fields` is not in the
path, so it becomes the query string:

```json
{"name": "users.show", "params": {"id": 42, "fields": "name"}}
```

```json
"/users/42?fields=name"
```

An unknown name or a missing placeholder value is an error from the tool (`No route is named nope.`,
`Missing route parameter id.`), not a URL.

## Tell a 404 from a 405

`match_route` separates them. A 405 means the path exists but not for that method, and lists the methods it does
accept (a `GET` route answers `HEAD` too):

```json
{"method": "DELETE", "path": "/users/42"}
```

```json
{"status": 405, "allowed": ["GET", "HEAD"]}
```

A 404 means no route matches the path. The pattern `{id:\d+}` only takes digits:

```json
{"method": "GET", "path": "/users/abc"}
```

```json
{"status": 404}
```

If `match_route` finds a route but `send_request` answers 404, the handler threw `HttpException(404)` itself, for
example for a record that does not exist.

## Debug a container error

`resolve_service` builds the service the way the app does and returns what came out. A service that builds gives
its type, and `has` says whether the container knew the id before building it:

```json
{"id": "Counter"}
```

```json
{"id": "Counter", "has": true, "type": "Counter"}
```

One that cannot be built gives the container's own error. `Mailer` is an interface and nothing binds it:

```json
{"id": "Mailer"}
```

```json
{"id": "Mailer", "has": false, "error": "Plumber\\Container\\Exception\\NotFoundException",
 "message": "No service registered for \"Mailer\". If it is an interface, bind it with $container->set(Foo::class, fn() => …); if it is a class, check its spelling and the autoloader."}
```

An unbound interface gives `NotFoundException`. A class whose constructor needs a value the container cannot
invent, such as `string $apiKey`, gives `ContainerException` instead, and its message names the parameter. So does a cycle, with its path
(`Circular dependency: A -> B -> A.`). Fix the binding in `bootstrap.php`, reconnect, and ask again.

## Try an endpoint

`send_request` takes `uri` as the path with an optional query string. It must start with `/`: `up` is refused with
an error instead of a misleading 404.

The handler sees the query string, the `Cookie` header as cookies and an urlencoded POST body as form fields, as
it would in a real request:

```json
{"method": "GET", "uri": "/users?after=50"}
```

```json
{"status": 200, "headers": {"Content-Type": ["application/json"]},
 "body": "{\"after\":\"50\"}", "encoding": "utf-8", "truncated": false}
```

A JSON body needs the `content-type` header, because `JsonBodyParser` only parses what announces itself as
JSON:

```json
{"method": "POST", "uri": "/users", "headers": {"content-type": "application/json"}, "body": "{\"name\":\"Ada\"}"}
```

```json
{"status": 200, "headers": {"Content-Type": ["application/json"]},
 "body": "{\"name\":\"Ada\"}", "encoding": "utf-8", "truncated": false}
```

Without the header the handler sees no input. The same request without `headers` answers `"body": "[]"`, and
it is a 200, so nothing says why.

When a request fails inside the app, the status is 500 and the body is only `{"error":"Internal Server Error"}`.
The cause goes to the app's logger, which by default writes to STDERR.
To see it in the body, build the app with `new App($container, debug: true)`: the 500 then carries the exception
class, message, file, line and trace, and `app_info` reports `"debug": true`. Do that only for a development app.

## Reading the response

- Each header is a list, so two `Set-Cookie` headers stay two.
- The body is cut at 64 KiB and `truncated` is `true`. The cut falls between characters, never inside one.
- A body that is not UTF-8 text, such as an image, comes back base64 and `encoding` is `"base64"`.
- A header value that is not UTF-8 (a Latin-1 filename) has its non-ASCII bytes written as octal escapes
  (`caf\351`), so the response is still JSON.
- If the app cannot be built at all (a failing `Responder` or logger binding), `send_request` returns a tool error
  with the exception class and message instead of a response. `resolve_service` shows the container's view of the
  binding.

## Pitfalls

**`send_request` runs the real app.** A `POST` that writes to the database writes to it, and event listeners run.
Point the app at a development database before connecting the server.

**The app is built once and lives as long as the server.** Every `send_request` goes through the same container,
like requests to a [FrankenPHP worker](/guide/runtimes). A service that keeps a value between calls keeps it
between requests:

```json
{"method": "GET", "uri": "/hits"}
```

The first call answers `{"hits":1}` in `body`, the second `{"hits":2}`. In production worker mode this is the bug
to look for: per-request state in a long-lived object leaks into the next request. Here it shows in two calls.
Restarting the server resets it.

**Edits are not picked up.** `bootstrap.php` is loaded when the server starts. After changing it or a route,
reconnect the server (`/mcp` in Claude Code, then **Reconnect**) before trusting an answer.

**Output is dropped.** STDOUT carries the protocol, so anything the app or `bootstrap.php` prints (an `echo`, a
`var_dump`) is discarded. Log to STDERR instead.

See also [AI agents](/guide/ai-agents): the agent skills, `llms.txt` and prompts for starting a project.
