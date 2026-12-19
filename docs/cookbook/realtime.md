---
description: "Push events to browsers with Server-Sent Events from a route, a realtime collection that resumes after a dropped connection, and WebSockets in a process of their own."
---

# SSE and WebSockets

## Server-sent events

Return a response whose body is an `EventStream` over a generator: each event the generator yields goes out as it is
produced.

<<< @/examples/app/src/Http/Controller/EventController.php#stream{php}

`SapiEmitter` echoes what `read()` returns and never flushes, so `read()` flushes the previous event first, through
both buffers: PHP's output buffer and the server's.

<<< @/examples/app/src/Realtime/Sse/EventStream.php#read{php}

A stream holds its PHP worker until it ends: cap it (`?count=`), limit how many a caller opens (`StreamThrottle`),
and size the worker pool for it.

## A realtime collection

`/live` is a task list that two windows edit together. Each write appends to a `changes` table, and
`GET /api/tasks/stream` tails it from the cursor in `Last-Event-ID`, so a reconnecting `EventSource` misses nothing.

<<< @/examples/app/src/Http/Controller/TaskController.php#stream{php}

<ProjectTree tree="live" initial="examples/app/src/Http/Controller/TaskController.php" />

## WebSockets

WebSockets need a process that owns its sockets, which a runtime that hands each request to a worker is not.
`bin/ws-server.php` is one: `stream_select()`, no PHP extension, behind your proxy's WebSocket upgrade. It takes
only clients that send `Authorization: Bearer` and its `WS_TOKEN`, and won't start without one. A request whose
`Origin` isn't in `WS_ALLOWED_ORIGINS` is refused, so by default no browser gets in: a browser can't set that header
on a WebSocket, so give it a short-lived ticket of its own. A client has 10 seconds to finish its handshake, and one
address at most 16 connections still on it: some 63 addresses can still take all 1,000 slots. Behind a proxy every
client has the proxy's address, so cap connections per client there too (nginx: `limit_conn`).

<ProjectTree tree="realtime" initial="examples/app/src/Realtime/WebSocket/Endpoint.php" />

Full code: [`Realtime/`](https://github.com/plumberphp/plumber/tree/main/examples/app/src/Realtime),
[`TaskController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/TaskController.php),
[`public/live/`](https://github.com/plumberphp/plumber/tree/main/examples/app/public/live).
