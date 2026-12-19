---
name: plumber-mcp
description: Uses the plumber MCP server (plumberphp/mcp) to ask a running Plumber PHP app about itself. Use when the plumber MCP tools (app_info, list_routes, match_route, route_url, resolve_service, send_request) are available and the task adds or changes a route, debugs a 404/405 or a container error, or tries an endpoint; also when setting the server up.
metadata:
  author: Nandor Dudas
  version: '2026.12.19'
---

# plumber-mcp

`plumberphp/mcp` is an MCP server. It loads the app that `bootstrap.php` returns and answers from the app's own
router and container, so an answer is what a real request would see. When the `plumber` server is connected, ask it
instead of reading source.

## Which tool answers what

| Question | Tool | Input | Answer |
| --- | --- | --- | --- |
| What am I running? | `app_info` | none | `php`, `bootstrap`, `debug`, `routes` (a count), `packages` (installed `plumberphp/*` versions) |
| Which routes exist, in which order? | `list_routes` | optional `method`, `path` (text the route pattern contains) | per route: `methods`, `path`, `name`, `handler`, `middleware` |
| Which route does this request reach? | `match_route` | `method`, `path` | `{status: 200, route, params}`, `{status: 405, allowed}` or `{status: 404}` |
| What is this named route's URL? | `route_url` | `name`, `params` | the URL; keys the path does not use become the query string |
| Can the container build this? | `resolve_service` | `id` | `{id, has, type}`, or `{id, has, error, message}` |
| What does this endpoint answer? | `send_request` | `method`, `uri`, optional `headers`, `body` | `status`, `headers`, `body`, `encoding`, `truncated` |

`match_route` takes the path only (`/users/42`): a query string or a path without the leading `/` is an error, not a
404. `send_request` takes a path with an optional query string, and refuses a path without `/` or a URL with a host.
Each header value is a string.

`route_url` with `{"name": "users.show", "params": {"id": 42, "expand": "team"}}` answers `"/users/42?expand=team"`.
`resolve_service` with `{"id": "App\\User\\UserRepositoryInterface"}` answers `{"id": …, "has": true, "type":
"App\\User\\InMemoryUserRepository"}`: the implementation the app injects.

## Add a route

1. `list_routes` with `path: "/users"`: see what exists and in which order. The first match wins.
2. Write the route and ask the user to reconnect the server (`/mcp` in Claude Code): it loads the app once.
3. `match_route` with `GET /users/42` to confirm it reaches the new handler:

   ```json
   {"status": 200, "route": {"methods": ["GET"], "path": "/users/{id:\\d+}", "name": "users.show",
    "handler": "UserController::show", "middleware": []}, "params": {"id": "42"}}
   ```

4. `send_request` to see the real answer. A JSON body needs the `content-type` header, or `JsonBodyParser` leaves
   the parsed body `null`:

   ```json
   {"method": "POST", "uri": "/users", "headers": {"content-type": "application/json"}, "body": "{\"name\":\"Ada\"}"}
   ```

   It answers `{"status": 201, "headers": {…}, "body": "{\"id\":1,\"name\":\"Ada\"}", "encoding": "utf-8",
   "truncated": false}`.

## Debug a 404 or 405

`match_route` separates the two. `DELETE /users/42` answers `{"status": 405, "allowed": ["GET", "HEAD"]}`.

A 404 from `match_route` means no route matches that path: compare it with `list_routes` (a constraint such
as `{id:\d+}` rejects `abc`). A request that `match_route` matches but `send_request` answers with 404 was
refused after routing: the handler threw `HttpException(Status::NotFound)`, mapped a missing record to 404, or a route
parameter does not fit its declared type (`/users/abc` for `int $id` with an unconstrained `{id}`).

## Debug a container error

`resolve_service` builds the service the way the app does and returns the container's own error: an unbound
interface gives `{"id": "Nope\\Thing", "has": false, "error": "Plumber\\Container\\Exception\\NotFoundException",
"message": …}`; a class needing a `string $apiKey` gives `ContainerException`. Fix `bootstrap.php`, reconnect, ask again.

## Rules

- **`send_request` runs the real app.** A `POST` writes to the configured database, and listeners run. Point
  the app at a development database before connecting.
- **A method the app does not know** (`FOO`) is answered like any request: `501`.
- **Reading the response.** The body is cut at 64 KiB (`truncated`). A body that is not UTF-8 text comes back
  base64 and `encoding` says so. A header with several values is a list.
- **An exception name and message from `send_request`** means the app can't be built (a failing `Responder` or
  logger binding): fix it; `resolve_service` shows the container's view.
- **`***` in a container error or a 5xx body is the server's mask, not the app's output**: the exception carried a
  credential there, a URL's `user:password@` or a password key's value (`password=`, `"password":`). Traces list
  calls without their arguments. Read settings from the environment, never from an answer.
- **After editing `bootstrap.php` or a route, reconnect** before trusting any answer.

## Set it up

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -e APP_DEBUG=1 -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it. `plumber-mcp [--allow-production] [path]` defaults to
`bootstrap.php` and fails with a message on stderr when the file does not return the `Plumber\App`, or returns one
without `debug: true` (`APP_DEBUG=1` turns it on for a bootstrap that reads it; `--allow-production` serves it
anyway). The check looks at the debug flag, not at where the database points: it is no guard against a production
`.env`. Guide: https://plumberphp.dev/mcp/
