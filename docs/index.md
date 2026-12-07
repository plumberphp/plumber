---
layout: home

hero:
  name: plumber-php
  text: Fits the pipes, then gets out of the way.
  tagline: A small, strictly typed PHP 8.5 micro-framework for JSON APIs. PSR all the way down, compiled routing, FrankenPHP worker mode, about 13 µs of framework per request.
  image:
    src: /logo.png
    alt: plumber-php mascot, a plumber holding a wrench and a pipe
  actions:
    - theme: brand
      text: Get started
      link: /guide/getting-started
    - theme: alt
      text: Benchmarks
      link: /reference/benchmarks
    - theme: alt
      text: GitHub
      link: https://github.com/nandordudas/plumber-php
    - theme: alt
      text: Packagist
      link: https://packagist.org/packages/nandordudas/plumber-php

features:
  - icon: 🔩
    title: PSR, not lookalikes
    details: Its own PSR-7 messages and PSR-17 factories, PSR-15 middleware and handlers, a PSR-11 container and PSR-3 logging. Swap any part for another implementation.
  - icon: 🚰
    title: Compiled routing
    details: Static paths in a hash map, dynamic routes grouped by literal prefix and combined into a few regexes. A match takes about 1 µs whether you have 20 routes or 1,000, and the first registered route still wins.
  - icon: ⚙️
    title: Worker mode by configuration
    details: The same app runs classic (php-fpm, one boot per request) or as a FrankenPHP worker (boot once, serve many). The entry script picks the runtime; the app never sniffs its environment.
  - icon: 🧰
    title: Handlers that read like code
    details: Route parameters are cast to the declared int, float, bool or backed enum; services come from the container by type; return an array, a string, null or a response.
  - icon: 🛡️
    title: Fails closed
    details: Every failure becomes a JSON response, PCRE limits are errors rather than silent 404s, logs can't be forged, bodies are capped, and the database reconnects after "server has gone away".
  - icon: 🐳
    title: Production Docker included
    details: FrankenPHP on serversideup/php, worker mode wired in Caddy, a read-only container with no capabilities, MariaDB, and a profiler and load generator for development.
---

## Thirty seconds of code

```sh
composer require nandordudas/plumber-php
```

```php
use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Middleware\JsonBodyParser;
use NandorDudas\Plumber\Runtime\SapiRuntime;

$app = new App(debug: true);

$app->middleware(JsonBodyParser::class);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);

new SapiRuntime()->run($app);
```

```sh
$ curl localhost:8080/hello/plumber
{"message":"Hello, plumber!"}

$ curl -i localhost:8080/users/abc
HTTP/1.1 404 Not Found
{"error":"Not Found"}
```

## From closure to controller

The same route, three ways: a closure, an attribute route with an injected repository, and an error
case answered with a 404.

<MagicMove />

## At a glance

| | |
|---|---|
| Framework cost per request (worker mode, in-process) | **≈ 13 µs**, about 77,000 requests/s on one core |
| Route match, 21 to 1,050 routes | **0.35 to 1.25 µs**, flat in the route count |
| HTTP through FrankenPHP in Docker, 32 connections | **25,000 to 31,000 requests/s**, p99 ≈ 4 ms |
| Runtime dependencies | PHP 8.5 with `ext-uri` and `ext-pdo`, the PSR interfaces, `nandordudas/result-php` |

See [Benchmarks](/reference/benchmarks) for how these were measured and how to reproduce them.
