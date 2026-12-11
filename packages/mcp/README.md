# plumber-mcp

An [MCP](https://modelcontextprotocol.io) server for [Plumber PHP](https://github.com/plumberphp/plumber)
apps. MCP is the protocol a coding agent (Claude Code, Cursor, Codex, VS Code) uses to call tools outside the
chat.

The server loads your app from `bootstrap.php` and answers from the app's own router and container, so the agent
asks the **running app** instead of guessing from source: which routes exist, which handler a request reaches,
how the container builds a service, and what an endpoint answers.

## Install and connect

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
does; otherwise the server prints why on STDERR and exits with 1.

If PHP or the database is only reachable inside Docker, run the server in the running container (`app` is the
service in your `compose.yaml`; `-T` is required because the client's pipe is not a terminal):

```sh
claude mcp add --scope project plumber -- docker compose exec -T app php vendor/bin/plumber-mcp bootstrap.php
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
- **`send_request` takes `uri` as `/path?query`**, starting with `/`. A JSON body needs the `content-type`
  header, or the handler sees no input.
- **A 500 body is only `{"error":"Internal Server Error"}`**; the cause goes to the app's logger (STDERR by
  default). With `debug: true` the body carries the exception and trace.
- **The body is cut at 64 KiB** (`truncated`); a body that is not UTF-8 text is base64 and `encoding` says so.
- **Anything the app prints is dropped**: STDOUT carries the protocol.

Every tool with a worked example: [Plumber PHP → MCP server](https://plumberphp.dev/mcp/).

## Requirements

PHP 8.5, `plumberphp/core` ^0.7. Built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).

## License

MIT

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/mcp`).
Issues and pull requests go there.
