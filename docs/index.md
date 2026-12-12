---
layout: home
description: "Plumber PHP: a small, strictly typed PHP 8.5 micro-framework for JSON APIs, with compiled routing and a FrankenPHP worker mode."

hero:
  name: Plumber PHP
  text: A small PHP 8.5 framework for JSON APIs.
  tagline: Strictly typed, built on the PSR interfaces, with compiled routing and a FrankenPHP worker mode, about {workerUs} µs of framework per request{onCpu}.
  image:
    src: /logo.png
    alt: The Plumber PHP plumber, bearded, smiling, hands on his hips
  actions:
    - theme: brand
      text: Get started
      link: /guide/getting-started
    - theme: alt
      text: Benchmarks
      link: /reference/benchmarks
    - theme: alt
      text: GitHub
      link: https://github.com/plumberphp/plumber
    - theme: alt
      text: Packagist
      link: https://packagist.org/packages/plumberphp/core

features:
  - icon: 🔩
    title: PSR interfaces
    details: Core has its own PSR-7 messages, PSR-17 factories, PSR-15 middleware, a PSR-11 container and a PSR-3 logger; plumberphp/events adds PSR-14. Bind another logger or factory in the container and the whole pipeline uses it.
  - icon: 🚰
    title: Compiled routing
    details: Static paths go in a hash map; dynamic routes are grouped by literal prefix and combined into a few regexes. For routes with distinct literal prefixes a match costs the same whatever the route count (see the figures below). The first registered route that matches still wins.
  - icon: ⚙️
    title: Classic or worker, by entry script
    details: The same app runs classic (php-fpm, one boot per request) or as a FrankenPHP worker (boot once, serve many). The entry script picks the runtime; the app never checks its environment.
  - icon: 🧰
    title: Typed handlers
    details: A route parameter arrives cast to the declared int, float, bool or backed enum, and a value that does not fit is a 404. Services come from the container by type. Return an array, a string, null or a response.
  - icon: 🛡️
    title: Failures are responses
    details: Every failure becomes a JSON response. A PCRE limit is an error, not a silent 404. Log lines escape control characters. JsonBodyParser rejects bodies over 128 KiB by default. plumberphp/database reconnects after the server drops a connection.
  - icon: 🐳
    title: Docker files included
    details: FrankenPHP on serversideup/php with worker mode wired in Caddy, a read-only production container with no capabilities, MariaDB, and a profiler and load generator for development.
---

## Thirty seconds of code

```sh
composer require plumberphp/core
```

```php
use Plumber\App;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ServerRequestInterface;

$app = new App();

$app->middleware(JsonBodyParser::class);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
$app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());

new SapiRuntime()->run($app);
```

A handler returns an array and the client gets JSON. `{name?}` is an optional path parameter, and
`{id:\d+}` limits `id` to digits. `JsonBodyParser` is middleware that decodes a JSON request body.

```sh
$ curl localhost:8080/hello/plumber
{"message":"Hello, plumber!"}

$ curl -X POST localhost:8080/echo -H 'Content-Type: application/json' -d '{"a":[1,2]}'
{"a":[1,2]}
```

Errors are JSON too, with the right status:

```sh
$ curl -i localhost:8080/users/abc
HTTP/1.1 404 Not Found
{"error":"Not Found"}

$ curl -i -X DELETE localhost:8080/users/7
HTTP/1.1 405 Method Not Allowed
Allow: GET, HEAD
{"error":"Method Not Allowed"}

$ curl -X POST localhost:8080/echo -H 'Content-Type: application/json' -d '{"a":'
{"error":"Malformed or too deeply nested JSON request body."}
```

[Getting started](/guide/getting-started) continues with return values, expected failures, services, and a
mistake that only shows in worker mode.

<!-- The tour, hidden for now: drop this comment line and the closing one to bring it back.

## The tour

Sixteen seconds of what it is, made with [nippo](https://herringtondarkholme.github.io/nippo/) (its source
is in `docs/media-src/tour`).

<video src="/media/tour.mp4" poster="/media/tour-poster.webp" controls muted playsinline preload="none"
  width="1920" height="1080" style="width: 100%; height: auto; border-radius: 12px"></video>
-->

## From closure to controller

The same route, three ways: a closure, an attribute route with an injected repository, and an error
case answered with a 404. Then what happens after a write: the use case announces it with an event.

<MagicMove />

## At a glance

<script setup>
import { data as machines } from './.vitepress/theme/bench.data'
import { computed } from 'vue'

const glance = computed(() => {
  const bench = machines.deploy
  if (!bench) return null
  const hello = bench.dispatch.rows.find(r => r.mode === 'worker' && r.path === '/hello')
  const us = bench.router.rows.map(r => r.us)
  const routes = bench.router.rows.map(r => r.routes)
  const env = bench.dispatch.environment
  return {
    worker: hello.us.toFixed(1),
    rps: (Math.round(hello.rps / 1000) * 1000).toLocaleString('en-US'),
    routeMin: Math.min(...us).toFixed(2),
    routeMax: Math.max(...us).toFixed(2),
    routesMin: Math.min(...routes).toLocaleString('en-US'),
    routesMax: Math.max(...routes).toLocaleString('en-US'),
    machine: `${machines.labels.deploy}, ${env.measuredAt}`,
  }
})
</script>

<table v-if="glance">
  <tbody>
    <tr><td>Framework cost per request (worker mode, in-process)</td><td><strong>≈ {{ glance.worker }} µs</strong>, about {{ glance.rps }} requests/s on one core</td></tr>
    <tr><td>Route match, {{ glance.routesMin }} to {{ glance.routesMax }} routes</td><td><strong>{{ glance.routeMin }} to {{ glance.routeMax }} µs</strong>, flat in the route count for distinct literal prefixes</td></tr>
    <tr><td>Runtime dependencies</td><td>PHP 8.5 with <code>ext-uri</code>, the PSR interfaces, <code>plumberphp/result-php</code>; the database layer, events, FrankenPHP workers and the MCP server are <a href="/guide/packages">opt-in packages</a></td></tr>
  </tbody>
</table>

<p v-if="glance">Measured on {{ glance.machine }} by <code>pnpm bench</code>, which the docs deploy runs before every build. GitHub's runners change CPU between deploys; the <a href="/reference/benchmarks">benchmarks</a> also show a fixed reference machine.</p>
<p v-else>No benchmark results in this build: run <code>pnpm bench</code> in <code>docs/</code>.</p>

See [Benchmarks](/reference/benchmarks) for how these were measured and how to reproduce them.
