# plumber-mcp

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/mcp)](https://packagist.org/packages/plumberphp/mcp)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/mcp)](https://packagist.org/packages/plumberphp/mcp/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/mcp/php)](https://packagist.org/packages/plumberphp/mcp)
[![License](https://img.shields.io/packagist/l/plumberphp/mcp)](LICENSE)

An [MCP](https://modelcontextprotocol.io) server for [Plumber PHP](https://github.com/plumberphp/plumber)
apps. MCP is the protocol a coding agent (Claude Code, Cursor, Codex, VS Code) uses to call tools outside the
chat.

The server loads your app from `bootstrap.php` and answers from the app's own router and container, so the agent
asks the **running app** instead of guessing from source: which routes exist, which handler a request reaches,
how the container builds a service, and what an endpoint answers.

## Install and connect

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -e APP_DEBUG=1 -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it, and teammates are asked to approve the server on first use.

Another client takes the same `command` and `args` in its own MCP settings. Cursor's `.cursor/mcp.json`, for example:

```json
{
    "mcpServers": {
        "plumber": {
            "command": "php",
            "args": ["vendor/bin/plumber-mcp", "bootstrap.php"],
            "env": { "APP_DEBUG": "1" }
        }
    }
}
```

`plumber-mcp [--allow-production] [path/to/bootstrap.php]` defaults to `bootstrap.php` in the current directory.
The file must `return` the `Plumber\App`, as [the example's](https://github.com/plumberphp/plumber/blob/main/examples/app/bootstrap.php)
does. If it does not, the server prints why on STDERR and exits with 1.

The server refuses an app built without `debug: true`, which looks like production: `send_request` runs real
requests against it. `APP_DEBUG=1` above turns debug on for a bootstrap that reads it, as the example's does
(`debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL)`). To serve an app that stays without debug, pass
`--allow-production` before the path. The check looks at the debug flag, not at where the database points: with a
production `.env`, `send_request` writes to production, so start the server with a development one.

If PHP or the database is only reachable inside Docker, run the server in the running container (`app` is the
service in your `compose.yaml`; `-T` is required because the client's pipe is not a terminal):

```sh
claude mcp add --scope project plumber -- docker compose exec -T -e APP_DEBUG=1 app php vendor/bin/plumber-mcp bootstrap.php
```

## Tools

| Tool | Input | Answers | Side effects |
| --- | --- | --- | --- |
| `app_info` | none | PHP version, bootstrap path, debug flag, route count, installed `plumberphp/*` versions | none |
| `list_routes` | optional `method`, `path` (text the pattern contains) | every route in matching order: methods, pattern, name, handler, route middleware | none |
| `match_route` | `method`, `path` | the route `METHOD /path` reaches and its parameters, or 404, or 405 with the allowed methods; the path only, no query string | none |
| `route_url` | `name`, optional `params` | a named route's URL; keys the path does not use become the query string | none |
| `resolve_service` | `id` | what the container builds for an id, or its error (an unbound interface, a parameter it can't fill, a cycle) | runs the binding's factory |
| `send_request` | `method`, `uri`, optional `headers`, `body` | status, headers and body of a request sent through the app in-process | **real**: the handler runs, so a database write happens |

For example, `match_route` with `{"method": "DELETE", "path": "/users/42"}` on an app that only has
`GET /users/{id:\d+}` answers a 405, not a 404:

```json
{"status": 405, "allowed": ["GET", "HEAD"]}
```

## Good to know

- **`send_request` runs the real app.** Use a development database.
- **The app is built once and lives as long as the server**, like a FrankenPHP worker: a service that keeps a
  value keeps it between requests. After changing `bootstrap.php` or a route, restart (reconnect) the server.
- **`send_request` takes `uri` as `/path?query`**, starting with `/`, never a URL with a host. A JSON body needs
  the `content-type` header, or the handler sees no input.
- **A 500 body is only `{"error":"Internal Server Error"}`**; the cause goes to the app's logger (STDERR by
  default). With `debug: true` the body carries the exception and trace.
- **Credentials in exception text come back as `***`**: a URL's `user:password@` and a password key's value
  (`password=`, `DB_PASSWORD=`, `"password":`) in a container error or a 5xx body, and traces list no argument
  values. Other secrets are not recognised: keep them out of exception messages. Responses below 500 come back as
  the app sent them, and the app's STDERR (its log lines) is not masked.
- **The body is cut at 64 KiB** (`truncated`); a body that is not UTF-8 text is base64 and `encoding` says so.
- **Anything the app prints is dropped**, and PHP reports its errors (a bootstrap that throws) on STDERR: STDOUT
  carries the protocol.

Every tool with a worked example: [Plumber PHP → MCP server](https://plumberphp.dev/mcp/).

## Requirements

PHP 8.5, `plumberphp/core` ^1.0. Built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).

## License

MIT

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/mcp`).
Issues and pull requests go there.
