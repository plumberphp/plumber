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

## What it is

Plumber PHP is a small, strictly typed PHP 8.5 framework for JSON APIs. Core has its own PSR-7 messages, PSR-15
middleware, a PSR-11 container and a PSR-3 logger, and nothing else you have to learn: a handler returns an array
and the client gets JSON. Anything that needs its own dependency (a database, events, FrankenPHP workers, queues,
a cache) is a [package](/guide/packages) you add when you need it. Expected failures are values and defects are
exceptions, so every failure is a JSON response with the right status.

## Thirty seconds of code

```sh
composer require plumberphp/core
```

```php [index.php]
<?php

use Plumber\{App, Middleware\JsonBodyParser};
use Psr\Http\Message\ServerRequestInterface as Request;

require __DIR__ . '/vendor/autoload.php';

$app = new App();

$app->middleware(JsonBodyParser::class);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
$app->post('/echo', static fn(Request $request): array => (array) $request->getParsedBody());

$app->run();
```

```sh
$ php -S localhost:8080 index.php &
$ curl localhost:8080/hello/plumber
{"message":"Hello, plumber!"}

$ curl -i localhost:8080/users/abc
HTTP/1.1 404 Not Found
{"error":"Not Found"}
```

## From closure to controller

The same route as a closure, as an attribute route with an injected repository, and with its error answered as a
404. Then what happens after a write: the use case announces it with an event.

<MagicMove />

## Where to start

[Getting started](/guide/getting-started) builds a notes API on SQLite in a few minutes. The
[cookbook](/cookbook/) has a recipe for each problem you will meet, and [Worker mode](/guide/worker-mode) is the one
rule to know before you deploy. The framework's cost per request is measured, not claimed:
[Benchmarks](/reference/benchmarks).
