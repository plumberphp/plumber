---
name: plumber-mcp
description: Uses the plumber MCP server (plumberphp/mcp) to ask a running Plumber PHP app about itself. Use when the plumber MCP tools (app_info, list_routes, match_route, route_url, resolve_service, send_request) are available and the task adds or changes a route, debugs a 404/405 or a container error, or tries an endpoint; also when setting the server up.
metadata:
  author: Nandor Dudas
  version: '2026.12.09'
---

# plumber-mcp

`plumberphp/mcp` is an MCP server. It loads the app that `bootstrap.php` returns and answers from the
app's own router and container, so an answer is what a real request would see. When the `plumber` server is
connected, ask it instead of reading source.

## Which tool answers what

| Question | Tool | Input | Answer |
| --- | --- | --- | --- |
| What am I running? | `app_info` | none | `php`, `bootstrap`, `debug`, `routes` (a count), `packages` (installed `plumberphp/*` versions) |
| Which routes exist, in which order? | `list_routes` | optional `method`, `path` (text the route pattern contains) | per route: `methods`, `path`, `name`, `handler`, `middleware` |
| Which route does this request reach? | `match_route` | `method`, `path` | `{status: 200, route, params}`, `{status: 405, allowed}` or `{status: 404}` |
| What is this named route's URL? | `route_url` | `name`, `params` | the URL; keys the path does not use become the query string |
| Can the container build this? | `resolve_service` | `id` | `{id, has, type}`, or `{id, has, error, message}` |
| What does this endpoint answer? | `send_request` | `method`, `uri`, optional `headers`, `body` | `status`, `headers`, `body`, `encoding`, `truncated` |

`match_route` takes the path only (`/users/42`). A query string, or a path without the leading `/`, is
refused with an error, not answered with a 404. `send_request` takes a path with an optional query string
(`/users?after=50`) and refuses a path without the leading `/` the same way.

Two more calls, for an app with a `users.show` route:

```json
{"name": "users.show", "params": {"id": 42, "expand": "team"}}
```

`route_url` answers `"/users/42?expand=team"`: `id` fills the placeholder, `expand` becomes the query string.

```json
{"id": "App\\User\\UserRepositoryInterface"}
```

`resolve_service` answers `{"id": "App\\User\\UserRepositoryInterface", "has": true, "type": "App\\User\\InMemoryUserRepository"}`
when the binding builds, so you know which implementation the app injects.

## Add a route

1. `list_routes` with `path: "/users"`: see what exists and in which order. The first match wins.
2. Write the route and ask the user to reconnect the server (`/mcp` in Claude Code). It loads the app once,
   so it still serves the old routes until then.
3. `match_route` with `GET /users/42` to confirm it reaches the new handler:

   ```json
   {"status": 200, "route": {"methods": ["GET"], "path": "/users/{id:\\d+}", "name": "users.show",
    "handler": "UserController::show", "middleware": []}, "params": {"id": "42"}}
   ```

4. `send_request` to see the real answer. A JSON body needs the `content-type` header, otherwise
   `JsonBodyParser` leaves the parsed body `null` and the handler sees no input:

   ```json
   {"method": "POST", "uri": "/users", "headers": {"content-type": "application/json"}, "body": "{\"name\":\"Ada\"}"}
   ```

   ```json
   {"status": 201, "headers": {"Content-Type": ["application/json"], "location": ["/users/1"]},
    "body": "{\"id\":1,\"name\":\"Ada\"}", "encoding": "utf-8", "truncated": false}
   ```

## Debug a 404 or 405

`match_route` separates the two. A 405 names the methods the path does accept:

```json
{"method": "DELETE", "path": "/users/42"}
```

```json
{"status": 405, "allowed": ["GET", "HEAD"]}
```

A 404 from `match_route` means no route matches that path: compare it with `list_routes` (a constraint such
as `{id:\d+}` rejects `abc`). A request that `match_route` matches but `send_request` answers with 404 was
refused after routing: the handler threw `HttpException(404)`, mapped a missing record to 404, or a route
parameter does not fit its declared type (`/users/abc` for `int $id` with an unconstrained `{id}`).

## Debug a container error

`resolve_service` builds the service the way the app does and returns the container's own error:

```json
{"id": "Nope\\Thing"}
```

```json
{"id": "Nope\\Thing", "has": false, "error": "Plumber\\Container\\Exception\\NotFoundException",
 "message": "No service registered for \"Nope\\Thing\". If it is an interface, bind it with $container->set(Foo::class, fn() => …); if it is a class, check its spelling and the autoloader."}
```

An unbound interface gives `NotFoundException`; a class whose constructor needs a `string $apiKey` gives
`ContainerException`. Fix the binding in `bootstrap.php`, reconnect, ask again. A `set()` factory runs once and
its result is kept, so `type` shows the class the app will inject.

## Rules

- **`send_request` runs the real app.** A `POST` writes to the configured database, and listeners run. Point
  the app at a development database before connecting.
- **A method the app does not know** (`FOO`) is answered like any request: `501 {"error":"Not Implemented"}`.
- **The handler sees** the query string, the `Cookie` header and an urlencoded POST body as a real request
  carries them.
- **Reading the response.** The body is cut at 64 KiB (`truncated`). A body that is not UTF-8 text comes back
  base64 and `encoding` says so. A header with several values (two `Set-Cookie`) is a list. A non-UTF-8 header
  value has its high bytes as octal escapes (`caf\351`).
- **An exception name and message from `send_request`** means the app itself cannot be built (a failing
  `Responder` or logger binding). Fix that binding; `resolve_service` shows the container's view.
- **After editing `bootstrap.php` or a route, reconnect** before trusting any answer.

## Set it up

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it. `plumber-mcp [path]` defaults to `bootstrap.php` and fails
with a message on stderr when the file does not return the `Plumber\App`. Guide: https://plumberphp.dev/mcp/
