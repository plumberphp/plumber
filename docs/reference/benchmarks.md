---
description: "Measured cost per request for routing, the pipeline and a whole request, how to measure over HTTP, and Plumber compared with Slim and Flight under the same conditions, failures included."
---

# Benchmarks

<script setup>
import BenchLocal from '../.vitepress/theme/BenchLocal.vue'
import BenchCompare from '../.vitepress/theme/BenchCompare.vue'
</script>

Three layers, from the inside out: route matching alone, a whole request in-process, and HTTP through FrankenPHP
in Docker. The scripts are in [`bench/`](https://github.com/plumberphp/plumber/tree/main/bench). Numbers move with
hardware and load, so compare runs on one machine only. This page never types a number: every figure is read from
the scripts' JSON when the site is built.

The docs deploy measures the first two on a GitHub runner whose CPU changes between deploys. The reference
machine, measured by hand with `pnpm bench:local`, stays the same from release to release. To check whether a
commit made requests faster, run the
[Bench compare](https://github.com/plumberphp/plumber/actions/workflows/bench-compare.yml) workflow: it
benchmarks two refs alternately on one runner.

<BenchLocal part="env" />

## Routing

`Router::match()` alone. Each step registers a static route, a parameter route and a deep route.

```sh
php -d opcache.enable_cli=1 bench/router.php
```

<BenchLocal part="router" />

The cost stays flat in the route count for routes with distinct literal prefixes, which is what this benchmark
builds. Routes under a shared or wildcard first segment share one regex and cost more as they grow. A 404 does two
lookups, to rule out a 405. A 405 is the slowest miss: the router looks up each other method to build `Allow`.

To time your own routes, register them on a `Router` and time `match()` for the lookups that matter. The first
call builds the matcher, so keep it out of the timing.

```php
use Plumber\{Http\Enum\Method, Routing\Router};

$router = new Router();
$router->get('/users/{id:\d+}', static fn(): null => null);

(void) $router->match(Method::Get, '/users/42'); // builds the matcher
$start = hrtime(true);
for ($i = 0; $i < 200_000; $i++) {
    (void) $router->match(Method::Get, '/users/42');
}
printf("%.2f µs\n", (hrtime(true) - $start) / 200_000 / 1e3);
```

## A whole request

`bench/dispatch.php` runs the full stack in-process, from `$_SERVER` to the emitted JSON (output buffered), on
one core. **Worker** reuses one booted app, as a FrankenPHP worker does. **Classic** builds the app for every
request, as php-fpm does.

```sh
php -d opcache.enable_cli=1 bench/dispatch.php
```

<BenchLocal part="dispatch" />

The req/s figures are one second divided by the time: not HTTP throughput, which also pays for the server and
the network. Worker mode wins because the boot happens once.

## HTTP

The Docker layer publishes no numbers: measure it on your hardware. The production image (FrankenPHP in worker
mode, opcache on, read-only container) and MariaDB run under [oha](https://github.com/hatoo/oha), inside the
Compose network so host port forwarding is not measured.

```sh
export API_KEY=$(openssl rand -hex 32) DB_PASSWORD=$(openssl rand -hex 16)
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml up -d --build --wait
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml \
  run --rm oha -z 15s -c 32 --no-tui http://app:8080/hello
```

`/hello` is a closure that returns JSON: the framework and FrankenPHP, no database. Read the result like this:

- **Requests/s** is what the server sustained. Compare runs on the same machine only.
- **p99** far above the median points at queueing, garbage collection or a noisy neighbour, not at routing.
- **Success rate** must be 100%. A lower rate means errors answered quickly, which inflates requests/s.
- The load generator shares the CPUs, so a result is a lower bound for the framework.

## Compared with Slim and Flight

The same JSON API, written once per framework, measured the same way. Slim and Flight are here because they are
micro-frameworks, the same kind of tool. Plumber is not the fastest everywhere, and the tables say so: a case that
failed is shown as a failure, not left out. If a measurement looks unfair to Slim or Flight, open an issue.

- **Same app, three times** ([`bench/compare/apps/`](https://github.com/plumberphp/plumber/tree/main/bench/compare/apps)):
  the same routes, controller, middleware and responses. Every sample first checks the status and the exact JSON
  body, so it never times an error under a success label.
- **One sample at a time.** A sample is one framework, one case, one runtime, in its own process or fresh
  FrankenPHP container. Each case runs in several passes, the frameworks take turns inside each, and the tables
  show the median.
- **In-process** times the request from globals to emitted JSON: the framework's own cost, with a `$_SERVER` as
  big as the one FrankenPHP hands a request. **HTTP** runs on FrankenPHP, classic (the entry script per request)
  and worker.
- **Tuned** is a second setup of every HTTP case: each framework with the production options its documentation
  recommends, shown next to the default, never instead of it.
- **Above a few connections the server decides**, not the framework. Those rows are shown but not tallied.

<BenchCompare />

Run it yourself:

```sh
cd bench/compare && composer install && composer install -d tools/phpbench && cd ../..
pnpm bench:compare      # resumable; refreshes the page after each sample
pnpm bench:instructions # instructions per request; needs Docker
```
