---
description: "Measured cost per request for routing, the pipeline and a whole request, with methodology."
---

# Benchmarks

Three layers, from the inside out: route matching alone, a whole request in-process, and HTTP through
FrankenPHP in Docker. The first two are scripts in [`bench/`](https://github.com/plumberphp/plumber/tree/main/bench);
run them yourself, numbers move with hardware and machine load.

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

GitHub's hosted runners change CPU from one deploy to the next, and the numbers move with them (an
AMD EPYC 7763 runs these about 1.7× slower than an Intel Xeon 6975P-C). Compare deploys only on the same CPU.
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

Flat in the route count for routes with distinct literal prefixes, which is what this benchmark builds. Routes under a shared or wildcard first segment share one regex and cost more as they grow. Before routes were grouped by literal prefix, the same table at 1,050 routes
cost 5.1 µs for the last static path, 6.2 µs for the last parameter route and 8.6 µs for the last deep
route on an Apple M5, because every lookup walked every combined regex.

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
classic 404 pays for building the route table of every method.

## HTTP

Not measured by the deploy: these need Docker and were run by hand on an Apple M5 (macOS, Low Power Mode
off), in a [Kiri](https://runkiri.com) 0.3.0 VM with Docker Engine 27.5.1, 6 CPUs and 8 GB, on 2026-12-08, commit
`c8d33b8`. The production image (FrankenPHP 1.14.1 with PHP 8.5.13 in worker mode, opcache, authoritative
classmap, read-only container) with MariaDB 11.8, under [oha](https://github.com/hatoo/oha) 1.17.0, run from
inside the Compose network so host port forwarding isn't measured: 32 connections for 15 seconds. Each
endpoint ran three times, taking turns; the table shows the middle run by requests/s.

```sh
export API_KEY=$(openssl rand -hex 32) DB_PASSWORD=$(openssl rand -hex 16)
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml up -d --build --wait
# /users/5 needs five users: POST /users five times, with Authorization: Bearer $API_KEY
docker compose -p plumber-bench -f compose.yaml -f compose.production.yaml run --rm oha -z 15s -c 32 --no-tui http://app:8080/hello
```

A separate project name (`-p plumber-bench`) gives the benchmark its own database volume, so it neither
reads nor changes your development data.

| Endpoint | Requests/s | p50 | p99 | p99.9 | Success |
|---|---:|---:|---:|---:|---:|
| `/hello`: closure, JSON | 29,312 | 0.95 ms | 3.61 ms | 7.53 ms | 100% |
| `/users/5`: controller, container, MariaDB query | 16,792 | 1.76 ms | 4.93 ms | 7.65 ms | 100% |
| `/nope`: 404 | 30,366 | 0.95 ms | 3.14 ms | 4.89 ms | 100% |

The three runs spanned 28,253 to 30,311 req/s on `/hello`, 16,665 to 17,812 on `/users/5` and 29,147 to
30,478 on `/nope`. The load generator shares the VM's CPUs with the server and the database, so treat these
as a lower bound for the framework, and the in-process numbers above as its actual cost.

## Profiling

The development image includes SPX. From the CLI:

```sh
SPX_ENABLED=1 SPX_REPORT=flat SPX_FP_LIMIT=20 php -d extension=spx -d opcache.enable_cli=1 bench/dispatch.php
```

In worker mode, close to half of the per-request time (about 45% in the last profile) goes into building the PSR-7 request from
globals (`ServerRequestCreator::fromGlobals()`); routing and the handler call are a small share.
