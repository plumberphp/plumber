---
description: "Measured cost per request for routing, the pipeline and a whole request, with methodology."
---

# Benchmarks

Three layers, from the inside out: route matching alone, a whole request in-process, and HTTP through
FrankenPHP in Docker. The first two are scripts in [`bench/`](https://github.com/plumberphp/plumber/tree/main/bench);
run them yourself, numbers move with hardware and machine load. For Plumber next to Slim and Flight under the same conditions, see
[Plumber, Slim and Flight](/reference/comparison). This page never types a number by hand: every
figure below is read from the script output files when the site is built, and the HTTP layer has no published
numbers, only the way to measure them.

<script setup>
import { data as machines } from '../.vitepress/theme/bench.data'
import { computed } from 'vue'

const bench = machines.deploy
const env = computed(() => bench?.dispatch.environment)
const refEnv = computed(() => machines.reference?.dispatch.environment)
// One table per machine: the deploy's runner, then the reference machine.
const sets = [
  { title: 'Deploy', bench: machines.deploy, label: machines.labels.deploy },
  { title: 'Reference machine', bench: machines.reference, label: machines.labels.reference },
].filter(set => set.bench)
const counts = b => [...new Set(b.router.rows.map(r => r.routes))]
const cases = [
  ['static', 'static path, registered last'],
  ['param-first', 'parameter route, registered first'],
  ['param-last', 'parameter route, registered last'],
  ['deep-last', 'deep route (/api/v1/res{n}/{id}/items/{item}), last'],
  ['no-match', 'no match (404)'],
]
const routeUs = (b, c, n) => b.router.rows.find(r => r.case === c && r.routes === n)?.us.toFixed(2)
const paths = [['/hello', 'closure, JSON'], ['/users/42', 'int parameter'], ['/static/19', ''], ['/nope', '404']]
const dispatch = (b, mode, path) => b.dispatch.rows.find(r => r.mode === mode && r.path === path)
const cell = (b, mode, path) => {
  const row = dispatch(b, mode, path)
  return `${row.us.toFixed(2)} µs · ${row.rps.toLocaleString('en-US')} req/s`
}
const speedup = computed(() => (bench ? (dispatch(bench, 'classic', '/hello').us / dispatch(bench, 'worker', '/hello').us).toFixed(1) : ''))
</script>

**Routing and whole-request numbers are measured on every docs deploy**, by the same workflow that builds
this page, so they always describe the published code. Each row is the median of five rounds.

<p v-if="env"><strong>Deploy:</strong> {{ env.cpu }} ({{ env.os }}), PHP {{ env.php }} CLI, opcache {{ env.opcache ? 'on' : 'off' }}, JIT {{ env.jit ? 'on' : 'off' }}; measured {{ env.measuredAt }}.</p>
<p v-else>No benchmark results in this build: run <code>pnpm bench</code> at the repository root.</p>

GitHub's hosted runners change CPU from one deploy to the next, and the numbers move with them. Compare deploys
only on the same CPU.
To check whether a commit made requests faster, run the
[Bench compare](https://github.com/plumberphp/plumber/actions/workflows/bench-compare.yml) workflow: it
benchmarks two refs on one runner, alternating them, and reports the change per row.

**The reference machine stays the same**, so its numbers compare from one release to the next. They are
measured by hand with `pnpm bench:local`, which refuses to run in macOS Low Power Mode or with uncommitted
changes in `packages/core/src/` or `bench/`, and they describe the commit named here, not necessarily the published code.

<p v-if="refEnv"><strong>Reference machine:</strong> {{ refEnv.cpu }} ({{ refEnv.os === 'Darwin' ? 'macOS' : refEnv.os }}), PHP {{ refEnv.php }} CLI, opcache {{ refEnv.opcache ? 'on' : 'off' }}, JIT {{ refEnv.jit ? 'on' : 'off' }}; measured {{ refEnv.measuredAt }} on commit <code>{{ refEnv.commit }}</code>.<strong v-if="machines.referenceStale"> The source has changed since that commit, so these may not describe the current code.</strong></p>

## Routing

`Router::match()` alone, 200,000 lookups per row. Each step registers a static route, a parameter route
and a deep route, so 1,050 routes means 350 of each.

```sh
php -d opcache.enable_cli=1 bench/router.php
```

<template v-for="set in sets" :key="set.title">
<p><strong>{{ set.title }}</strong> ({{ set.label }})</p>
<table>
  <thead><tr><th>Lookup</th><th v-for="n in counts(set.bench)" :key="n" style="text-align: right">{{ n.toLocaleString('en-US') }} routes</th></tr></thead>
  <tbody>
    <tr v-for="[key, label] in cases" :key="key"><td>{{ label }}</td><td v-for="n in counts(set.bench)" :key="n" style="text-align: right">{{ routeUs(set.bench, key, n) }} µs</td></tr>
  </tbody>
</table>
</template>

The cost is flat in the route count for routes with distinct literal prefixes, which is what this benchmark
builds. Routes under a shared or wildcard first segment share one regex and cost more as they grow.

A static route is the cheapest lookup, a route with parameters costs more, and a miss depends on what is missing:

- a **404** does two lookups, one in the method's table and one in a table of all methods, to rule out a 405;
- a **405** (the path exists under other methods) is the slowest miss: the router then looks up each other method
  to build the `Allow` header.

### Measure your own routes

The benchmark's route table is synthetic. To time yours, register them on a `Router` and time `match()` for the
lookups that matter. The first call builds the matcher, so keep it out of the timing. `match()` returns a
`Result` that must not be ignored, hence the `(void)` casts.

```php
use Plumber\Http\Enum\Method;
use Plumber\Routing\Router;

require __DIR__ . '/vendor/autoload.php';

$router = new Router();
$router->get('/users', static fn(): null => null);
$router->get('/users/{id:\d+}', static fn(): null => null);
$router->post('/users', static fn(): null => null);

$lookups = ['/users/42' => Method::Get, '/nope' => Method::Get, '/users' => Method::Delete];
$n = 200_000;

foreach ($lookups as $path => $method) {
    (void) $router->match($method, $path); // builds the matcher: not timed
    $start = hrtime(true);
    for ($i = 0; $i < $n; $i++) {
        (void) $router->match($method, $path);
    }
    $us = (hrtime(true) - $start) / $n / 1e3;
    printf("%-6s %-10s %5.2f µs\n", $method->value, $path, $us);
}
```

It prints the method, the path and the µs per match, one line per lookup. Run it with
`php -d opcache.enable_cli=1` as the benchmark scripts do. On the example above `DELETE /users` (a 405) is the
slowest line and `GET /nope` (a 404) the fastest.

## A whole request

`bench/dispatch.php` runs the full stack in-process: `$_SERVER` → `ServerRequest` → error middleware →
routing → handler → JSON → emitter (output buffered), 50,000 requests per row, one core.

- **worker** reuses one booted app, as a FrankenPHP worker does;
- **classic** builds the app (container, router, 22 routes) for every request, as php-fpm does.

```sh
php -d opcache.enable_cli=1 bench/dispatch.php
```

<template v-for="set in sets" :key="set.title">
<p><strong>{{ set.title }}</strong> ({{ set.label }})</p>
<table>
  <thead><tr><th>Path</th><th style="text-align: right">worker</th><th style="text-align: right">classic</th></tr></thead>
  <tbody>
    <tr v-for="[path, note] in paths" :key="path"><td><code>{{ path }}</code>{{ note ? ` (${note})` : '' }}</td><td style="text-align: right">{{ cell(set.bench, 'worker', path) }}</td><td style="text-align: right">{{ cell(set.bench, 'classic', path) }}</td></tr>
  </tbody>
</table>
</template>

The req/s figures are one core running requests back to back, in-process: one second divided by the time.
They are not HTTP throughput, which also pays for the server and the network and spreads over every core;
see [HTTP](#http) for that.

<span v-if="bench">On <code>/hello</code>, worker mode is {{ speedup }}× faster</span><span v-else>Worker mode is faster</span>: the boot (container, routes, compiled tables) happens once. A
classic 404 pays for a little more: the request builds the route table for its own method and the table of all
methods, a 200 only the first.

## HTTP

This layer needs Docker, so the docs build does not run it and publishes no numbers for it. Measure it yourself:
the production image (FrankenPHP in worker mode, opcache on, authoritative classmap, read-only container) with
MariaDB, under [oha](https://github.com/hatoo/oha), run from inside the Compose network so host port forwarding
is not measured.

```sh
export API_KEY=$(openssl rand -hex 32) DB_PASSWORD=$(openssl rand -hex 16)
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml up -d --build --wait
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml \
  run --rm oha -z 15s -c 32 --no-tui http://app:8080/hello
```

`-z 15s` runs for 15 seconds, `-c 32` keeps 32 connections open. A separate project name (`-p plumber-bench`)
gives the benchmark its own database volume, so it neither reads nor changes your development data.

`/hello` is a closure that returns JSON: the framework and FrankenPHP, no database. `/users/5` goes through a
controller, the container and a MariaDB query. It needs five users first (`POST /users` takes no key):

```sh
for i in 1 2 3 4 5; do
  curl -s -X POST localhost:8080/users -H 'content-type: application/json' \
    -d "{\"name\":\"User $i\",\"email\":\"user$i@example.com\"}"
done
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml \
  run --rm oha -z 15s -c 32 --no-tui http://app:8080/users/5
```

`/nope` measures a 404. Read the result like this:

- **Requests/s** is what the server sustained at 32 connections. Compare runs on the same machine only.
- **p99** is the latency 99% of requests stayed under. A p99 far above the median points at queueing, garbage
  collection or a noisy neighbour, not at routing.
- **Success rate** must be 100%. A lower rate means errors answered quickly, which inflates requests/s.
- Run each endpoint more than once, taking turns. The load generator shares the machine's CPUs with the server and
  the database, so a result is a lower bound for the framework, and the in-process numbers above are its actual
  cost.

Run the loop once per fresh database: a second run answers `409` for the emails already taken. If a development
stack already uses port 8080, stop it first or set `APP_PORT`.

## Profiling

The development image includes SPX, a PHP profiler. From the CLI, on a machine where the `spx` extension is
installed (the Docker development image is one):

```sh
SPX_ENABLED=1 SPX_REPORT=flat SPX_FP_LIMIT=20 php -d extension=spx -d opcache.enable_cli=1 bench/dispatch.php
```

The report lists the 20 most expensive functions. In worker mode, building the PSR-7 request from globals
(`ServerRequestCreator::fromGlobals()`) costs more than `App::handle()` does for a trivial route, which covers
routing, the handler and the JSON encoding. Time both on your machine to see it, without a profiler:

```php
use Plumber\App;
use Plumber\Http\ServerRequestCreator;

require __DIR__ . '/vendor/autoload.php';

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/hello', 'HTTP_HOST' => 'localhost'];

$app = new App();
$app->get('/hello', static fn(): array => ['message' => 'Hello, world!']);
$creator = new ServerRequestCreator();
$request = $creator->fromGlobals();

$time = static function (Closure $call): float {
    $call(); // warm up
    $start = hrtime(true);
    for ($i = 0; $i < 100_000; $i++) {
        $call();
    }

    return (hrtime(true) - $start) / 100_000 / 1e3;
};

printf("fromGlobals  %.2f µs\n", $time($creator->fromGlobals(...)));
printf("App::handle  %.2f µs\n", $time(static fn() => $app->handle($request)));
```

Run it with `php -d opcache.enable_cli=1`. `bench/dispatch.php` sets `$_SERVER` the same way. Profile your own app
before optimizing anything.
