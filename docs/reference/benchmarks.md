# Benchmarks

Three layers, from the inside out: route matching alone, a whole request in-process, and HTTP through
FrankenPHP in Docker. The first two are scripts in [`bench/`](https://github.com/nandordudas/plumber-php/tree/main/bench);
run them yourself, numbers move with hardware and machine load.

**Machine:** Apple M5, PHP 8.5.13 CLI with opcache enabled and JIT off; Docker Desktop VM with 6 CPUs
and 8 GB for the HTTP runs. Measured on 2026-12-07.

## Routing

`Router::match()` alone, 200,000 lookups per row. Each step registers a static route, a parameter route
and a deep route, so 1,050 routes means 350 of each.

```sh
php -d opcache.enable_cli=1 bench/router.php
```

| Lookup | 21 routes | 210 routes | 1,050 routes |
|---|---:|---:|---:|
| static path, registered last | 0.35 µs | 0.36 µs | 0.35 µs |
| parameter route, registered first | 0.64 µs | 0.66 µs | 0.67 µs |
| parameter route, registered last | 0.66 µs | 0.64 µs | 0.65 µs |
| deep route (`/api/v1/res{n}/{id}/items/{item}`), last | 0.94 µs | 0.96 µs | 0.98 µs |
| no match (404) | 1.11 µs | 1.19 µs | 1.25 µs |

Flat in the route count. Before routes were grouped by literal prefix, the same table at 1,050 routes
cost 5.1 µs for the last static path, 6.2 µs for the last parameter route and 8.6 µs for the last deep
route, because every lookup walked every combined regex.

A 404 costs the most because the router must also look under every other method to choose between 404
and 405 with an `Allow` header.

## A whole request

`bench/dispatch.php` runs the full stack in-process: `$_SERVER` → `ServerRequest` → error middleware →
routing → handler → JSON → emitter (output buffered), 50,000 requests per row, one core.

- **worker** reuses one booted app, as a FrankenPHP worker does;
- **classic** builds the app (container, router, 22 routes) for every request, as php-fpm does.

```sh
php -d opcache.enable_cli=1 bench/dispatch.php
```

| Path | worker | classic |
|---|---:|---:|
| `/hello` (closure, JSON) | 12.97 µs · 77,071 req/s | 37.95 µs · 26,349 req/s |
| `/users/42` (int parameter) | 13.71 µs · 72,957 req/s | 38.75 µs · 25,808 req/s |
| `/static/19` | 13.15 µs · 76,063 req/s | 38.23 µs · 26,158 req/s |
| `/nope` (404) | 14.70 µs · 68,037 req/s | 59.88 µs · 16,701 req/s |

Worker mode is about three times faster: the boot (container, routes, compiled tables) happens once. A
classic 404 pays for building the route table of every method.

## HTTP

The production image (FrankenPHP worker mode, opcache, authoritative classmap, read-only container)
under [oha](https://github.com/hatoo/oha), run from inside the Compose network so host port forwarding
isn't measured: 32 connections for 15 seconds.

```sh
docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
docker compose -f compose.yaml -f compose.production.yaml run --rm oha -z 15s -c 32 --no-tui http://app:8080/hello
```

| Endpoint | Requests/s | p50 | p99 | p99.9 | Success |
|---|---:|---:|---:|---:|---:|
| `/hello`: closure, JSON | 24,921 | 1.11 ms | 4.29 ms | 8.58 ms | 100% |
| `/users/5`: controller, container, MariaDB query | 12,694 | 2.22 ms | 7.76 ms | 18.35 ms | 100% |
| `/nope`: 404 | 25,293 | 1.11 ms | 4.01 ms | 8.42 ms | 100% |

Earlier runs the same day reached 30,000 to 31,000 req/s on `/hello` and 16,000 to 18,000 on
`/users/5`. The load generator shares the VM's CPUs with the server and the database, so treat these
as a lower bound for the framework, and the in-process numbers above as its actual cost.

## Profiling

The development image includes SPX. From the CLI:

```sh
SPX_ENABLED=1 SPX_REPORT=flat SPX_FP_LIMIT=20 php -d extension=spx -d opcache.enable_cli=1 bench/dispatch.php
```

In worker mode, close to half of the per-request time (about 45% in the last profile) goes into building the PSR-7 request from
globals (`ServerRequestCreator::fromGlobals()`); routing and the handler call are a small share.
