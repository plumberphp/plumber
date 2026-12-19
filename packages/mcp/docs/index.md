---
description: "plumberphp/mcp: an MCP server that lets a coding agent read the routes, match paths, build URLs, resolve services and send requests to your running Plumber app."
---

# MCP server

[plumberphp/mcp](https://github.com/plumberphp/plumber/tree/main/packages/mcp) is an
[MCP](https://modelcontextprotocol.io) server: it loads your app from `bootstrap.php` and answers from its own router
and container, so an agent gets what a real request would reach, not a guess.

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -e APP_DEBUG=1 -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it. In Docker, prefix the command with `docker compose exec -T app`.
`bootstrap.php` must `return` the `Plumber\App`. The server refuses an app built without `debug: true`: `APP_DEBUG=1`
turns it on for a bootstrap that reads it, `--allow-production` overrides the check. The check looks at the debug
flag, not at where the database points: with a production `.env`, `send_request` writes to production.

Six tools: `app_info`, `list_routes`, `match_route`, `route_url`, `resolve_service` and `send_request`.
`resolve_service` runs the binding's factory, and `send_request` sends a real request through the app in process.

The examples run against this `bootstrap.php`:

```php
<?php

use Plumber\{App, Container\Container, Middleware\JsonBodyParser};
use Psr\Http\Message\ServerRequestInterface as Request;

final class Counter { public int $hits = 0; }

$container = new Container();
$container->set(Counter::class, static fn(): Counter => new Counter());
$app = new App($container);
$app->middleware(JsonBodyParser::class);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id])->name('users.show');
$app->post('/users', static fn(Request $r): array => (array) $r->getParsedBody());
$app->get('/hits', static fn(Counter $c): array => ['hits' => ++$c->hits]);
return $app;
```

## Find a route

An agent sends the arguments and gets the answer:

```json
{"method": "GET", "path": "/users/42"}
```

```json
{"status": 200, "route": {"methods": ["GET"], "path": "/users/{id:\\d+}", "name": "users.show",
 "handler": "Closure at /app/bootstrap.php:12", "middleware": []}, "params": {"id": "42"}}
```

A class handler is `Class::method`; a closure is its file and line. A 404 means no route matches; a 405 means the
path exists but not for that method (`DELETE /users/42` gets `{"status": 405, "allowed": ["GET", "HEAD"]}`). If
`match_route` finds a route but `send_request` answers 404, the handler threw `HttpException(Status::NotFound)` itself.

`route_url` turns `users.show` and `{"id": 42, "fields": "name"}` into `/users/42?fields=name`; an unknown name or a
missing placeholder value is an error (`No route is named nope.`), not a URL.

## Debug a container error

`resolve_service` builds the service the way the app does: `Counter` answers
`{"id": "Counter", "has": true, "type": "Counter"}`. An id nothing binds gives `NotFoundException`; a constructor
value the container can't invent, or a cycle, gives `ContainerException`.

## Try an endpoint

`uri` starts with `/` and may carry a query string. A JSON body needs the `content-type` header, because
`JsonBodyParser` only parses what announces itself as JSON: `POST /users` with `{"name":"Ada"}` and no header answers
a 200 with the body `[]`. A failure inside the app is a 500 with a generic body, or the exception and trace in a debug
app.

## Pitfalls

- **`send_request` runs the real app**, so a `POST` that writes to the database writes to it.
- **The app is built once and lives as long as the server**, like a [worker](/guide/worker-mode). This request answers
  `{"hits":1}` in `body`, then `{"hits":2}`:

```json
{"method": "GET", "uri": "/hits"}
```

- **Credentials in exception text come back as `***`**: a URL's `user:password@` and a password key's value
  (`password=`, `DB_PASSWORD=`, `"password":`), in a container error and in a 5xx body, where a debug app puts the
  exception. Traces list no argument values. Only these shapes: keep other secrets out of exception messages.
  Responses below 500 come back as the app sent them, and the app's STDERR (its log lines) is not masked: a client
  may keep it.
- **Edits are not picked up.** Reconnect after changing `bootstrap.php`.
- **STDOUT carries the protocol**, so an `echo` is discarded and PHP reports its errors on STDERR. Log to STDERR. See
  [AI agents](/guide/ai-agents).
