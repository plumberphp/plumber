---
name: plumber-mcp
description: Uses the plumber MCP server (plumberphp/mcp) to ask a running Plumber PHP app about itself. Use when the plumber MCP tools (app_info, list_routes, match_route, route_url, resolve_service, send_request) are available and the task adds or changes a route, debugs a 404/405 or a container error, or tries an endpoint; also when setting the server up.
metadata:
  author: Nandor Dudas
  version: '2026.12.08'
---

# plumber-mcp

When the `plumber` MCP server (package `plumberphp/mcp`) is connected, its answers come from the
app itself, so prefer them over reading source:

- `app_info` for the PHP version, bootstrap path, debug flag, route count and installed plumber package versions.
- `list_routes` before adding or changing a route: the existing paths, names and matching order.
- `match_route` to see which handler a request reaches, or why it is a 404 or 405. Pass the path only (`/users/42`):
  a query string or a path without the leading `/` is refused, not answered with a 404.
- `route_url` for a named route's URL; values are strings or integers, and extra ones become the query string.
- `resolve_service` when the container can't build a class: it runs the binding's factory and returns the
  container's own error.
- `send_request` to try an endpoint after a change. It runs the real app; writes are real. Pass the path with
  an optional query string (`/users?after=50`); a path without the leading `/` is refused. The handler sees the
  query string, the `Cookie` header and an urlencoded POST body as a real request carries them. A header with
  several values (two `Set-Cookie`) is a list; a body that is not text comes back base64, `encoding` says so; a
  non-UTF-8 header value has its high bytes as octal escapes (`caf\351`). If the call fails with an exception
  name and message, the app itself can't be built: fix that binding, `resolve_service` shows the container's view.

The server loads the app once: after changing bootstrap.php or a route, ask the user to reconnect it
(`/mcp` in Claude Code) before trusting its answers.

## Set it up

```sh
composer require --dev plumberphp/mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

Point the app at a development database: `send_request` runs the real app. Guide: https://plumberphp.dev/mcp/
