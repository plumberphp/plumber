---
description: "plumberphp/mcp: an MCP server that lets coding agents read routes, match paths, build URLs, resolve services and send requests to the running app."
---

# MCP server

[plumberphp/mcp](https://github.com/plumberphp/plumber/tree/main/packages/mcp) loads your app from `bootstrap.php` and lets the
agent ask the **running app** instead of guessing from source.

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it, and teammates are asked to approve the server on first
use. Other clients take the same command in their `mcpServers` file (`.cursor/mcp.json` for Cursor):

```json
{
    "mcpServers": {
        "plumber": { "command": "php", "args": ["vendor/bin/plumber-mcp", "bootstrap.php"] }
    }
}
```

| Tool | Answers | Side effects |
| --- | --- | --- |
| `app_info` | PHP version, bootstrap path, debug flag, route count, plumber package versions | none |
| `list_routes` | every route in matching order: methods, pattern, name, handler, middleware | none |
| `match_route` | which route `METHOD /path` reaches and its parameters, or 404 / 405; the path only, no query string | none |
| `route_url` | a named route's URL; placeholder values are strings or integers, the rest become the query string | none |
| `resolve_service` | what the container builds for an id, or the container's error | runs the binding's factory |
| `send_request` | status, headers and body of a request sent through the app in-process (`/path?query`, starting with `/`); the handler sees the query string, cookies and an urlencoded form body | **real**: writes are written |

`send_request` returns each response header as a list (two `Set-Cookie` stay two) and the body cut at 64 KiB
(`truncated`); a body that is not UTF-8 text, such as an image, is base64 and `encoding` says so. A header value
that is not UTF-8 (a Latin-1 filename) has its non-ASCII bytes written as octal escapes (`caf\351`). When the app
cannot be built at all (a failing `Responder` or logger binding) the tool answers with the exception and its message.

The app is loaded when the server starts. After changing `bootstrap.php` or a route, reconnect it: `/mcp`
in Claude Code, then **Reconnect**. Point it at a development database: `send_request` runs the real app.

