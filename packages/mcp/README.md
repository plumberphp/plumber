# plumber-mcp

An [MCP](https://modelcontextprotocol.io) server for [Plumber PHP](https://github.com/plumberphp/plumber)
apps. It loads your app from `bootstrap.php` and lets a coding agent (Claude Code, Cursor, Codex, VS Code)
ask the **running app** instead of guessing from source: which routes exist, which handler a request
reaches, how the container builds a service, and what an endpoint answers.

```sh
composer require --dev plumberphp/mcp
```

## Tools

| Tool | Answers | Side effects |
| --- | --- | --- |
| `app_info` | PHP version, bootstrap path, debug flag, route count, installed plumber package versions | none |
| `list_routes` | every route in matching order: methods, path pattern, name, handler, route middleware; filter by method or path text | none |
| `match_route` | which route a `METHOD /path` reaches and its parameters, or 404, or 405 with the allowed methods; the path only, no query string | none |
| `route_url` | a named route's URL; extra values (strings or integers) become the query string | none |
| `resolve_service` | what the container builds for an id, or its error (an unbound interface, a parameter it can't fill, a cycle) | runs the binding's factory |
| `send_request` | status, headers and body of a request sent through the app in-process (`/path?query`, starting with `/`); the handler sees the query string, cookies and an urlencoded form body | **real**: a POST that writes to the database writes to it |

`send_request` returns each response header as a list (two `Set-Cookie` stay two) and the body cut at 64 KiB
(`truncated`); a body that is not UTF-8 text, such as an image, is base64 and `encoding` says so. A header value
that is not UTF-8 (a Latin-1 filename) has its non-ASCII bytes written as octal escapes (`caf\351`). When the app
cannot be built at all (a failing `Responder` or logger binding) the tool answers with the exception and its message.

The app is loaded once, when the agent starts the server: restart the server after changing
`bootstrap.php` or a route. Anything the app prints is dropped (STDOUT carries the protocol); logs go to
STDERR.

## Set up

The server runs `vendor/bin/plumber-mcp [path/to/bootstrap.php]` (default: `bootstrap.php` in the current
directory). The file must return the `Plumber\App`, as the
[example's](https://github.com/plumberphp/plumber/blob/main/example/bootstrap.php) does.

**Claude Code**, shared with the team through `.mcp.json`:

```sh
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

**Any client with an `mcpServers` file** (`.mcp.json`, Cursor's `.cursor/mcp.json`):

```json
{
    "mcpServers": {
        "plumber": {
            "command": "php",
            "args": ["vendor/bin/plumber-mcp", "bootstrap.php"]
        }
    }
}
```

**Docker**: run it where the app's extensions and environment are, for example
`"command": "docker", "args": ["compose", "exec", "-T", "app", "php", "vendor/bin/plumber-mcp", "bootstrap.php"]`.

Use it on a development database: `send_request` runs the real app.

Documentation: [Plumber PHP → MCP server](https://plumberphp.dev/mcp/).

## Requirements

PHP 8.5, `plumberphp/core` ^0.5. Built on the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).

## License

MIT

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/mcp`).
Issues and pull requests go there.
