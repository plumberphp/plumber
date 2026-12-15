---
description: "Plumber, Slim and Flight under the same conditions: time and memory in-process (PHPBench) and over HTTP on FrankenPHP (classic and worker), with and without routes, controllers, middleware and request bodies, across connections, payload and response sizes; and what each does with hostile requests. Failures included, and a tuned setup (JIT, preload, each framework's production options) next to the default one for the core cases."
---

# Plumber, Slim and Flight

The same JSON API, written once per framework, measured the same way. Nothing here is tuned for Plumber: where
Plumber is slower, the tables say so, and a case that failed is shown as a failure, not left out. Every number is
the default setup of each framework; a few HTTP cases also show each framework's [tuned setup](#the-tuned-setup),
next to the default one.

::: info Why this page exists
This page is about transparency, not winning. Plumber started in December 2026, while Slim and Flight have
been used in production for over a decade. Slim and Flight are here for one reason only: they are micro-frameworks, the same
kind of tool as Plumber. It doesn't need to be the fastest, and in places it isn't. The page
shows what Plumber costs and where it falls short, so you can decide with the numbers in front of you. The
setup and the code of all three apps are in [`bench/compare/`](https://github.com/plumberphp/plumber/tree/main/bench/compare); if a measurement looks unfair to
Slim or Flight, open an issue.
:::

<script setup>
import { data } from '../.vitepress/theme/compare.data'
import { computed, ref } from 'vue'

const fws = ['plumber', 'slim', 'flight']
const names = { plumber: 'Plumber', slim: 'Slim', flight: 'Flight', raw: 'No framework' }
const colors = { plumber: '#6366f1', slim: '#f59e0b', flight: '#14b8a6', raw: '#94a3b8' }
// Tuned: the same hue, a darker shade and a hatched fill (the shade alone is not the only difference, for readers who
// cannot tell the hues apart). Both shades work on the light and the dark theme.
const tunedColors = { plumber: '#3730a3', slim: '#b45309', flight: '#0f766e' }
const hatchStyle = fw => ({ background: `repeating-linear-gradient(135deg, ${tunedColors[fw]} 0 3px, rgba(255, 255, 255, .5) 3px 5px)` })
const env = data?.environment
const progress = data?.progress
const inproc = data?.inproc ?? []
const http = data?.http ?? []
const runtime = ref('worker')
const fmt = n => (n == null ? '—' : n.toLocaleString('en-US'))
const pct = progress ? Math.round(progress.done / progress.total * 100) : 0

// Rows are { key, by: { fw: row | undefined } }: a run in progress has holes, and every cell copes with them.
const inprocRows = mode => [...new Set(inproc.filter(r => r.mode === mode).map(r => r.scenario))]
  .map(key => ({ key, by: Object.fromEntries(fws.map(fw => [fw, inproc.find(r => r.mode === mode && r.scenario === key && r.fw === fw)])) }))
// The no-framework baseline (raw) sits next to a row, never in `by`: it is the server's ceiling, not a contender.
// The noise floor in percent (bench/compare/report.php): the case's own A/A figure, else the runtime's typical one;
// null until A/A samples exist. The tuned rows use the default setups' floor.
const noise = env?.noise
const noiseFloor = (caseKey, rt) => noise && Object.keys(noise.cases).length ? (noise.cases[`${rt}|${caseKey}`] ?? noise.global[rt] ?? null) : null
const httpRows = (group, rt) => [...new Set(http.filter(r => r.group === group && r.runtime === rt && r.fw !== 'raw').map(r => r.label))]
  .map(key => {
    const find = (fw, runtime = rt) => http.find(r => r.group === group && r.runtime === runtime && r.label === key && r.fw === fw)
    // tuned: the same case in the tuned runtime (every HTTP case but the no-framework one); holes until measured.
    const caseKey = http.find(r => r.group === group && r.runtime === rt && r.label === key)?.case
    return { key, floor: noiseFloor(caseKey, rt), by: Object.fromEntries(fws.map(fw => [fw, find(fw)])), raw: find('raw'), tuned: Object.fromEntries(fws.map(fw => [fw, find(fw, `${rt}-tuned`)])) }
  })
const hasRaw = group => http.some(r => r.group === group && r.fw === 'raw')

const value = (row, fw, field) => row.by[fw]?.[field] ?? null
const series = (rows, field) => fws.map(fw => ({ label: names[fw], color: colors[fw], data: rows.map(r => value(r, fw, field) ?? 0) }))
// Each framework's default series, followed by its tuned one when any row of the chart has tuned data.
const hasTuned = rows => rows.some(r => fws.some(fw => r.tuned[fw]))
const httpSeries = (rows, field, withRaw) => [
  ...fws.flatMap(fw => [
    { label: names[fw], color: colors[fw], data: rows.map(r => value(r, fw, field) ?? 0) },
    ...(hasTuned(rows) ? [{ label: `${names[fw]} tuned`, color: tunedColors[fw], hatched: true, data: rows.map(r => r.tuned[fw]?.[field] ?? 0) }] : []),
  ]),
  ...(withRaw ? [{ label: names.raw, color: colors.raw, data: rows.map(r => r.raw?.[field] ?? 0) }] : []),
]
const anyTuned = http.some(r => r.runtime.endsWith('-tuned'))
const gain = (row, fw) => {
  const d = row.by[fw]?.rps, t = row.tuned[fw]?.rps
  return d && t ? `${t >= d ? '+' : '−'}${Math.abs(Math.round((t / d - 1) * 100))}%` : ''
}
// The gap to the best framework among the tuned values, like ratio() for the default ones.
// How far the best other framework is ahead of Plumber, in percent (negative: Plumber leads the runner-up).
const lead = by => {
  const others = fws.filter(fw => fw !== 'plumber' && by[fw]?.rps && !by[fw].error).map(fw => by[fw].rps)
  return by.plumber?.rps && !by.plumber.error && others.length ? (Math.max(...others) / by.plumber.rps - 1) * 100 : null
}
// A gap inside the noise floor is a tie, whoever is ahead.
const isTie = (by, floor) => floor != null && lead(by) != null && Math.abs(lead(by)) <= floor
const verdict = (by, floor) => isTie(by, floor) ? 'tie' : ratio({ by }, 'rps', false) || (best({ by }, 'rps', false) === 'plumber' ? 'best' : '')
const tunedRatio = row => row.floor != null && isTie(row.tuned, row.floor) ? 'tie' : ratio({ by: row.tuned }, 'rps', false) || (best({ by: row.tuned }, 'rps', false) === 'plumber' ? 'best' : '')
// The winner of a row: only among frameworks that answered every request; a failed run cannot win.
const best = (row, field, lower) => {
  const ok = fws.filter(fw => value(row, fw, field) != null && !row.by[fw]?.error)
  if (ok.length < 2) return null
  return ok.reduce((a, b) => (lower ? value(row, b, field) < value(row, a, field) : value(row, b, field) > value(row, a, field)) ? b : a)
}
const ratio = (row, field, lower) => {
  const w = best(row, field, lower)
  const p = value(row, 'plumber', field)
  if (!w || w === 'plumber' || p == null || row.by.plumber?.error) return ''
  const r = lower ? p / value(row, w, field) : value(row, w, field) / p
  return `${r.toFixed(2)}×`
}

const groups = [
  ['scenario', 'Scenarios', 'Each feature on its own, 16 connections.'],
  ['concurrency', 'Connections', 'The same routes with 1 to 256 connections. The server runs on 4 CPUs and the load generator on the other 2, so they never share one; No framework is a bare PHP script sending the same hello response, the most the server itself can do.'],
  ['payload', 'Request body size', 'A JSON body parsed and echoed back, POST, 16 connections.'],
  ['methods', 'Methods', 'The same echo route, 1 KB JSON body, over each method.'],
  ['response', 'Response size', 'A list endpoint returning 10, 100 and 1,000 items.'],
  ['slow', 'Long requests', 'A handler that waits 5 ms, as if on a database: the framework cost disappears behind the wait.'],
]

const tally = rowsList => Object.fromEntries(['plumber', 'slim', 'flight', 'none'].map(k => [k, 0]))
const count = (rowsList, field, lower) => {
  const t = tally()
  for (const row of rowsList) t[best(row, field, lower) ?? 'none']++
  return t
}
// HTTP rows the tally counts: one per distinct case (a case can sit in two groups), and none where something else
// decides: the 5 ms wait, or 64+ connections, where the server and the Docker VM do (see Findings).
const tallied = rt => {
  const seen = new Set()
  return groups.filter(g => g[0] !== 'slow').flatMap(g => httpRows(g[0], rt)).filter(row => {
    const any = fws.map(fw => row.by[fw]).find(Boolean)
    if (!any || any.c >= 64 || seen.has(any.case)) return false
    seen.add(any.case)
    return true
  })
}
const wins = computed(() => ({
  'In-process, worker': [count(inprocRows('worker'), 'us', true), inprocRows('worker').length],
  'In-process, classic': [count(inprocRows('classic'), 'us', true), inprocRows('classic').length],
  'HTTP, FrankenPHP worker': [count(tallied('worker'), 'rps', false), tallied('worker').length],
  'HTTP, FrankenPHP classic': [count(tallied('classic'), 'rps', false), tallied('classic').length],
}))
// Plumber's median throughput as a share of another framework's, over the tallied HTTP rows of a runtime.
const pctOf = (rt, other) => {
  const ratios = tallied(rt).filter(r => r.by.plumber?.rps && r.by[other]?.rps).map(r => r.by.plumber.rps / r.by[other].rps).sort((a, b) => a - b)
  return ratios.length ? `${Math.round(ratios[Math.floor(ratios.length / 2)] * 100)}%` : '…'
}
// Instructions per request (bench/compare/instructions/run.php): rows shaped like inprocRows, the tuned setup beside them.
const insn = data?.instructions ?? null
const insnRows = mode => [...new Set((insn?.rows ?? []).filter(r => r.mode === mode).map(r => r.scenario))].map(key => {
  const find = (fw, tuned) => insn.rows.find(r => r.mode === mode && r.scenario === key && r.fw === fw && r.tuned === tuned)
  return { key, by: Object.fromEntries(fws.map(fw => [fw, find(fw, false)])), tuned: Object.fromEntries(fws.map(fw => [fw, find(fw, true)])) }
})
const insnCell = r => r?.error ? 'failed' : r?.ir != null ? fmt(r.ir) : '…'
const failures = computed(() => [...inproc, ...http].filter(r => r.error))
const hello = (fw, mode = 'worker') => inproc.find(r => r.fw === fw && r.scenario === 'hello' && r.mode === mode)
const security = data?.security
const securityRows = security ? Object.entries(security.checks).map(([id, check]) => ({ id, ...check, by: Object.fromEntries(fws.map(fw => [fw, security.results.find(r => r.check === id && r.fw === fw)])) })) : []
const safeCount = fw => securityRows.filter(row => row.by[fw]?.safe).length
// Rows of the memory table (both modes) where each framework takes the least.
const memWins = computed(() => {
  const rows = [...inprocRows('worker'), ...inprocRows('classic')]
  return { ...count(rows, 'peakKb', true), rows: rows.length }
})
</script>

<p v-if="!data">No comparison results in this build: run <code>pnpm bench:compare</code>.</p>

<template v-if="data">

<div v-if="!progress.complete" class="custom-block warning"><p class="custom-block-title">Measuring</p><p>{{ fmt(progress.done) }} of {{ fmt(progress.total) }} samples ({{ pct }}%, pass {{ progress.pass }} of {{ env.passes }}), last at {{ progress.updatedAt }}. Medians settle as passes complete; the page refreshes on its own in <code>pnpm docs:dev</code>.</p></div>

**Measured on** {{ env.cpu }} ({{ env.os === 'Darwin' ? 'macOS' : env.os }}), PHP {{ env.php }} CLI with opcache {{ env.opcache ? 'on' : 'off' }}
and JIT {{ env.jit ? 'on' : 'off' }} in-process; {{ env.http.server }}, {{ env.http.php }}, for HTTP. Versions:
{{ env.versions.plumber }}; {{ env.versions.slim }}; {{ env.versions.flight }}.

## Same conditions

- **Same app, three times.** The same routes, controller, middleware and responses, in
  [`bench/compare/apps/`](https://github.com/plumberphp/plumber/tree/main/bench/compare/apps). Every sample first
  checks the status and the exact JSON body, so a sample never times an error under a success label.
- **Same container.** Slim and Flight resolve the controller through PHP-DI, as their docs suggest; Plumber through
  its own container. All three autowire the same `Greeter` into it.
- **Same middleware.** Three that each add a header. Slim needs its routing and error middleware to answer a 404 at
  all, and Plumber adds its own, so those count too.
- **One sample at a time.** A sample is one framework, one case, one runtime: its own process (in-process) or its
  own fresh FrankenPHP container (HTTP). Each case is measured in {{ env.passes }} passes and the tables show the
  median; the frameworks take turns inside every pass, so drift lands on all three alike.
- **Warm-up.** Before the first HTTP sample of a run and of every pass (and after a wait for Docker or Low Power
  Mode), the harness loads a raw hello server for 12 seconds with the same load generator and discards the result:
  the first samples after a cold start or an idle spell run low for reasons outside PHP (Docker's VM, the CPU clock).
  A single odd sample left over is absorbed by the median over the passes.
- **In-process** times the whole request from globals to emitted JSON with {{ env.inproc }}. No server, no socket:
  the framework's own cost. Memory is the peak of that process above PHPBench's own. `$_SERVER` is the one FrankenPHP really hands a request, 50-odd
  entries with the environment variables, captured from the HTTP setup.
- **Tuned** is a second setup of every HTTP case (the no-framework floor excepted, it has nothing to tune): each
  framework with the production options its documentation recommends, on a PHP tuned the same way for all three
  ([the list](#the-tuned-setup)), on the same server shape and CPU pinning. It is measured beside the default one
  and shown next to it, never instead of it.
- **Noise.** Plumber is measured twice in the same pass (an A/A pair) for the scenario cases, one large response
  and one large request body, in both runtimes, and the difference between the two is how much measuring alone
  moves a number. A gap in "Plumber vs best" inside that floor is shown as a tie. The bars stay as measured.
- **Server time.** In worker mode each worker also records, for every request, the time from FrankenPHP
  receiving it to the end of the response, and the harness reads the median after the load
  ([`Stats.php`](https://github.com/plumberphp/plumber/blob/main/bench/compare/src/Stats.php)). It leaves out the
  network and the load generator, but it includes any wait for a free PHP thread: a framework that is the bottleneck
  at a given number of connections shows its queue in this figure too. With one connection it is processing time alone.
- **HTTP** is {{ env.http.server }}, loaded by {{ env.http.client }}. *Classic* runs the entry script per request,
  as php-fpm does; *worker* boots the app once per worker.

## In-process: worker mode

One booted app, reused for every request. Lower is better.

<ClientOnly>
<BenchChart :labels="inprocRows('worker').map(r => r.key)" :series="series(inprocRows('worker'), 'us')" unit="µs per request" :height="360" />
</ClientOnly>

<table>
  <thead><tr><th>Scenario</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">Plumber vs best</th></tr></thead>
  <tbody>
    <tr v-for="row in inprocRows('worker')" :key="row.key">
      <td>{{ row.key }}</td>
      <td v-for="fw in fws" :key="fw" style="text-align: right" :style="{ fontWeight: best(row, 'us', true) === fw ? 700 : 400 }" :title="row.by[fw]?.error">{{ row.by[fw]?.error ? 'failed' : row.by[fw] ? `${row.by[fw].us.toFixed(2)} µs` : '…' }}</td>
      <td style="text-align: right">{{ ratio(row, 'us', true) || (best(row, 'us', true) === 'plumber' ? 'best' : '') }}</td>
    </tr>
  </tbody>
</table>

## In-process: classic mode

The app is built for every request. Lower is better.

<ClientOnly>
<BenchChart :labels="inprocRows('classic').map(r => r.key)" :series="series(inprocRows('classic'), 'us')" unit="µs per request" :height="360" />
</ClientOnly>

<table>
  <thead><tr><th>Scenario</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">Plumber vs best</th></tr></thead>
  <tbody>
    <tr v-for="row in inprocRows('classic')" :key="row.key">
      <td>{{ row.key }}</td>
      <td v-for="fw in fws" :key="fw" style="text-align: right" :style="{ fontWeight: best(row, 'us', true) === fw ? 700 : 400 }" :title="row.by[fw]?.error">{{ row.by[fw]?.error ? 'failed' : row.by[fw] ? `${row.by[fw].us.toFixed(2)} µs` : '…' }}</td>
      <td style="text-align: right">{{ ratio(row, 'us', true) || (best(row, 'us', true) === 'plumber' ? 'best' : '') }}</td>
    </tr>
  </tbody>
</table>

### Boot cost and footprint

Building the app alone, and the PHP files one `hello` request loads (under php-fpm, every request loads them
again).

<table>
  <thead><tr><th></th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th></tr></thead>
  <tbody>
    <tr><td>Build the app</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ hello(fw, 'classic')?.bootUs != null ? `${hello(fw, 'classic').bootUs.toFixed(1)} µs` : '…' }}</td></tr>
    <tr><td>PHP files loaded</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ hello(fw)?.files ?? '…' }}</td></tr>
  </tbody>
</table>

<template v-if="insn">

## Instructions per request

CPU instructions executed for one request, counted with valgrind in Linux ([`bench/compare/instructions/`](https://github.com/plumberphp/plumber/tree/main/bench/compare/instructions)): the same apps, scenarios and checked answers as above, with opcache on and the JIT off (it emits code at run time, which an instruction count cannot hold steady, so the tuned setup's JIT is not in these figures). The same case counted again differs by under {{ Math.max(0.01, Math.ceil(insn.maxSpreadPct * 100) / 100) }}%, far steadier than any time on this machine, but it is not time: cache and memory stalls and branch misses cost cycles that an instruction does not show. *Worker* is one request on a booted app; *classic* is the app built plus one request. Lower is better; the hatched figure is the tuned setup.

<table v-for="mode in ['worker', 'classic']" :key="mode" class="cmp">
  <caption style="caption-side: top; text-align: left; font-weight: 600">{{ mode === 'worker' ? 'Worker' : 'Classic' }}</caption>
  <thead><tr><th>Scenario</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">Plumber vs best</th></tr></thead>
  <tbody>
    <tr v-for="row in insnRows(mode)" :key="row.key">
      <td>{{ row.key }}</td>
      <td v-for="fw in fws" :key="fw" style="text-align: right" :title="row.by[fw]?.error">
        <span :style="{ fontWeight: best(row, 'ir', true) === fw ? 700 : 400 }">{{ insnCell(row.by[fw]) }}</span>
        <template v-if="row.tuned[fw]"><br><small class="tuned" :title="row.tuned[fw].error ?? 'tuned'"><i class="swatch" :style="hatchStyle(fw)" />{{ insnCell(row.tuned[fw]) }}</small></template>
      </td>
      <td style="text-align: right">
        {{ ratio(row, 'ir', true) || (best(row, 'ir', true) === 'plumber' ? 'best' : '') }}
        <br><small class="tuned"><i class="swatch" style="background: #6366f1" />{{ ratio({ by: row.tuned }, 'ir', true) || (best({ by: row.tuned }, 'ir', true) === 'plumber' ? 'best' : '') }}</small>
      </td>
    </tr>
  </tbody>
</table>

</template>

## Memory

Peak memory above PHPBench's own, lower is better. **Worker**: one app serving every request of an iteration (one
warm-up request, then 2,000; each iteration in a fresh process, the highest of the ten shown), so memory a framework
keeps per request shows up here. Flight's worker figures grow with the number of requests: its `start()` adds its
error and exception handlers to PHP's handler stacks on every call and never removes them. **Classic**: one build and one request,
what a php-fpm request takes; a loop of builds would also count garbage that a php-fpm process never lives long
enough to collect.

<ClientOnly>
<BenchChart :labels="inprocRows('worker').map(r => r.key)" :series="series(inprocRows('worker'), 'peakKb')" unit="KB, worker" :height="320" />
</ClientOnly>

<ClientOnly>
<BenchChart :labels="inprocRows('classic').map(r => r.key)" :series="series(inprocRows('classic'), 'peakKb')" unit="KB, classic (one request)" :height="320" />
</ClientOnly>

<table>
  <thead><tr><th>Scenario</th><th>Mode</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th></tr></thead>
  <tbody>
    <template v-for="mode in ['worker', 'classic']" :key="mode">
      <tr v-for="row in inprocRows(mode)" :key="mode + row.key">
        <td>{{ row.key }}</td><td>{{ mode }}</td>
        <td v-for="fw in fws" :key="fw" style="text-align: right" :style="{ fontWeight: best(row, 'peakKb', true) === fw ? 700 : 400 }">{{ row.by[fw]?.peakKb != null ? `${fmt(row.by[fw].peakKb)} KB` : '…' }}</td>
      </tr>
    </template>
  </tbody>
</table>

## Over HTTP

<div v-if="anyTuned" class="legend">
  <p>
    <strong>Default</strong> <span v-for="fw in fws" :key="fw" class="chip"><i class="swatch" :style="{ background: colors[fw] }" />{{ names[fw] }}</span>
    <span class="gap" />
    <strong>Tuned</strong> <span v-for="fw in fws" :key="fw" class="chip"><i class="swatch" :style="hatchStyle(fw)" />{{ names[fw] }}</span>
  </p>
  <p><small>Where a case has a <strong>tuned</strong> value, it sits next to the default one: a hatched, darker bar of
  the same hue, and a third line in the cell with the difference. Tuned means every framework runs with the
  PHP settings that suit production (the tracing JIT, a preloaded app, a bigger opcache, no assertions) and with the
  production options its own documentation recommends: Slim a route cache, a compiled PHP-DI container and Nyholm
  PSR-7; Flight its recommended production configuration and a compiled PHP-DI container; Plumber its documented worker runtime
  (<code>FrankenPhpWorkerRuntime</code>) and a controller built once instead of autowired per request. The server is the same for all three. Every knob is listed under
  <a href="#the-tuned-setup">the tuned setup</a>. The "Plumber vs best" column compares the default setups; the tuned
  gap is the labelled line under it.</small></p>
</div>

<p v-if="env.noise && Object.keys(env.noise.cases).length"><small><strong>tie</strong>: the gap in "Plumber vs best" is inside the noise floor, which is how far two runs of the <em>same</em> Plumber app differ
  in this setup (the A/A pairs of {{ Object.keys(env.noise.cases).length }} cases, the median over the passes: typically ±{{ env.noise.global.worker }}% in worker mode and
  ±{{ env.noise.global.classic }}% in classic, the 75th percentile of the cases' own floors, used for a case without a pair); the tuned rows use the same floor.
  In the worker tables <strong>server x µs</strong> is the median time from FrankenPHP receiving the request to the end of the response, inside the server: no network, no load generator, the same
  span for all three, but it includes any wait for a free PHP thread, so a framework that is the bottleneck shows its queue too; with one connection it is processing time alone.</small></p>

<p>
  Runtime:
  <button v-for="rt in ['worker', 'classic']" :key="rt" class="runtime" :class="{ active: runtime === rt }" @click="runtime = rt">FrankenPHP {{ rt }}</button>
</p>

<template v-for="[group, title, note] in groups" :key="group">

<h3 :id="`http-${group}`">{{ title }}</h3>

<p>{{ note }} Requests per second, higher is better; p99 latency under each.</p>

<ClientOnly>
<BenchChart :labels="httpRows(group, runtime).map(r => r.key)" :series="httpSeries(httpRows(group, runtime), 'rps', hasRaw(group))" unit="requests per second" :height="300" />
</ClientOnly>

<table class="cmp">
  <thead><tr><th>Case</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th v-if="hasRaw(group)" style="text-align: right">{{ names.raw }}</th><th style="text-align: right">Plumber vs best</th></tr></thead>
  <tbody>
    <tr v-for="row in httpRows(group, runtime)" :key="row.key">
      <td>{{ row.key }}</td>
      <td v-for="fw in fws" :key="fw" style="text-align: right" :style="{ fontWeight: best(row, 'rps', false) === fw ? 700 : 400 }" :title="row.by[fw]?.error">
        <template v-if="row.by[fw]?.error">failed · {{ row.by[fw].successPct }}% ok</template>
        <template v-else-if="row.by[fw]">{{ fmt(row.by[fw].rps) }}<br><small>p99 {{ row.by[fw].p99ms }} ms</small><template v-if="row.by[fw].serverUs != null"><br><small title="Median time from FrankenPHP receiving the request to the end of the response, including any wait for a free PHP thread">server {{ row.by[fw].serverUs }} µs</small></template></template>
        <template v-else>…</template>
        <template v-if="row.tuned[fw]">
          <br v-if="row.by[fw] && !row.by[fw].error">
          <small class="tuned" :title="row.tuned[fw].error ?? 'tuned'"><i class="swatch" :style="hatchStyle(fw)" />
            <template v-if="row.tuned[fw].error">failed · {{ row.tuned[fw].successPct }}% ok</template>
            <template v-else><span style="font-weight: 600">{{ fmt(row.tuned[fw].rps) }}</span> <span class="gain">{{ gain(row, fw) }}</span></template>
          </small>
          <template v-if="row.tuned[fw].serverUs != null"><br><small class="tuned" title="Median time from FrankenPHP receiving the request to the end of the response, tuned setup, including any wait for a free PHP thread"><i class="swatch" :style="hatchStyle(fw)" />server {{ row.tuned[fw].serverUs }} µs</small></template>
        </template>
      </td>
      <td v-if="hasRaw(group)" style="text-align: right; opacity: .7" :title="row.raw?.error">
        <template v-if="row.raw?.error">failed · {{ row.raw.successPct }}% ok</template>
        <template v-else-if="row.raw">{{ fmt(row.raw.rps) }}<br><small>p99 {{ row.raw.p99ms }} ms</small></template>
        <template v-else-if="row.key.startsWith('hello')">…</template>
      </td>
      <td style="text-align: right" :title="row.floor != null ? `noise floor ±${row.floor}%` : undefined">{{ verdict(row.by, row.floor) }}<template v-if="tunedRatio(row)"><br><small class="tuned" title="Plumber vs best, tuned setups"><i class="swatch" :style="hatchStyle('plumber')" />tuned {{ tunedRatio(row) }}</small></template></td>
    </tr>
  </tbody>
</table>

</template>

## The tuned setup

<p v-if="!env.tuning">Not measured in this build.</p>
<template v-else>

What "tuned" means, and the reason for each knob. The server is the same for all three (4 CPUs, 4 threads and
workers); a tuned sample runs the same case and is checked against the same exact response as a default one, so
a knob that changed an answer would have shown as a failure. Every HTTP case is measured tuned
({{ env.tuning.cases.length }} cases, in worker and in classic mode), except the no-framework floor.

<template v-for="[key, title] in [['php', 'PHP, the same for all three'], ['plumber', 'Plumber'], ['slim', 'Slim'], ['flight', 'Flight']]" :key="key">

<h3 :id="`tuned-${key}`">{{ title }}</h3>

<p v-if="env.tuning.notes[key]">{{ env.tuning.notes[key] }}</p>

<table v-if="env.tuning.knobs[key].length">
  <thead><tr><th>Setting</th><th>Why</th><th>Source</th></tr></thead>
  <tbody>
    <tr v-for="k in env.tuning.knobs[key]" :key="k.knob">
      <td><code>{{ k.knob }}</code></td><td>{{ k.why }}</td><td><a :href="k.source">{{ k.source.replace('https://', '') }}</a></td>
    </tr>
  </tbody>
</table>

<details v-if="env.tuning.considered?.[key]?.length">
<summary>Everything else its documentation offers, and why it is not a knob</summary>
<table>
  <thead><tr><th>Option</th><th>Verdict</th><th>Why</th><th>Source</th></tr></thead>
  <tbody>
    <tr v-for="c in env.tuning.considered[key]" :key="c.item">
      <td>{{ c.item }}</td><td>{{ c.verdict }}</td><td>{{ c.why }}</td><td><a :href="c.source">{{ c.source.replace('https://', '') }}</a></td>
    </tr>
  </tbody>
</table>
</details>

</template>

</template>

## Hostile requests

The same requests sent to each app over HTTP (FrankenPHP worker mode), every framework as configured for the
benchmark: production settings, no debug output, the JSON body parser each one documents. A check is **safe** when
the answer is the one an API should give; the status and the start of the body are what came back.

<p v-if="!security">Not measured in this build: run <code>php bench/compare/security.php</code>.</p>
<template v-else>

<table>
  <thead><tr><th>Request</th><th v-for="fw in fws" :key="fw">{{ names[fw] }}</th></tr></thead>
  <tbody>
    <tr v-for="row in securityRows" :key="row.id">
      <td><strong>{{ row.label }}</strong><br><small>{{ row.why }}</small></td>
      <td v-for="fw in fws" :key="fw" :title="row.by[fw]?.excerpt">
        <template v-if="row.by[fw]">{{ row.by[fw].safe ? '✅ safe' : '❌ unsafe' }}<br><small>{{ row.by[fw].status }} <code>{{ row.by[fw].excerpt.slice(0, 48) || '(empty)' }}</code></small></template>
        <template v-else>…</template>
      </td>
    </tr>
    <tr><td><strong>Safe answers</strong></td><td v-for="fw in fws" :key="fw"><strong>{{ safeCount(fw) }} of {{ securityRows.length }}</strong></td></tr>
  </tbody>
</table>

Slim and Flight can be made to answer most of these safely: a body size limit in the server or a middleware, a
stricter body parser, Flight's method override turned off. The table shows what each does as set up here, which is
what an app gets until someone does that work.

</template>

## Failures

Every sample that did not get the expected answer for every request, as measured. None is retried away.

<p v-if="failures.length === 0">None so far.</p>
<table v-else>
  <thead><tr><th>Framework</th><th>Where</th><th>Case</th><th style="text-align: right">Failed runs</th><th style="text-align: right">Answered right</th><th>What the client saw</th></tr></thead>
  <tbody>
    <tr v-for="f in failures" :key="`${f.fw}${f.runtime ?? f.mode}${f.label ?? f.scenario}${f.group ?? ''}`">
      <td>{{ names[f.fw] }}</td><td>{{ f.runtime ? `HTTP ${f.runtime}` : `in-process ${f.mode}` }}</td><td>{{ f.label ?? f.scenario }}</td>
      <td style="text-align: right">{{ f.failedRuns }} of {{ f.samples }}</td><td style="text-align: right">{{ f.successPct }}%</td><td><code>{{ f.error }}</code></td>
    </tr>
  </tbody>
</table>

## Tally

Rows won, counted from the tables above: each distinct case once, a row with a failure won only among the
frameworks that did not fail, "none" for a row with fewer than two results so far. Long requests and 64+
connections are left out, since the wait and the server decide those, not the framework. A win by a hair is still
a win here, so read it next to the tables: over HTTP most rows are within the spread between runs.

<table>
  <thead><tr><th></th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">none</th><th style="text-align: right">Rows</th></tr></thead>
  <tbody>
    <tr v-for="(entry, title) in wins" :key="title"><td>{{ title }}</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ entry[0][fw] }}</td><td style="text-align: right">{{ entry[0].none }}</td><td style="text-align: right">{{ entry[1] }}</td></tr>
  </tbody>
</table>

## Verdict

Counted from the tables above, on this machine:

<ul>
  <li><strong>In-process</strong>, Plumber is fastest in {{ wins['In-process, worker'][0].plumber }} of {{ wins['In-process, worker'][1] }} worker-mode rows and {{ wins['In-process, classic'][0].plumber }} of {{ wins['In-process, classic'][1] }} classic ones. Its routing cost stays flat as routes are added, where Flight tries routes one by one.</li>
  <li><strong>Memory</strong>: Plumber takes the least in {{ memWins.plumber }} of {{ memWins.rows }} rows of the memory table. Flight's worker rows grow with every request served; Plumber's and Slim's don't.</li>
  <li><strong>Over HTTP in worker mode</strong>, Plumber's median throughput is {{ pctOf('worker', 'flight') }} of Flight's and {{ pctOf('worker', 'slim') }} of Slim's.</li>
  <li><strong>Over HTTP in classic mode</strong> (php-fpm shape), Plumber's median is {{ pctOf('classic', 'flight') }} of Flight's and {{ pctOf('classic', 'slim') }} of Slim's. Every request loads the framework's classes again, and Flight loads the fewest (the PHP files row above).</li>
  <li><strong>Hostile requests</strong>: Plumber answers {{ safeCount('plumber') }} of {{ securityRows.length }} safely, Slim {{ safeCount('slim') }}, Flight {{ safeCount('flight') }}.</li>
  <li><strong>Long requests</strong> (a 5 ms wait) erase the differences: all three serve the same.</li>
</ul>

</template>

## Findings along the way

- **What this round changed in Plumber.** The first runs here showed Plumber taking more memory per request than
  it needed. These changes are all in the tables above:
  - a JSON body now stays a string instead of being copied into a `php://temp` stream and read back;
  - `php://input` is opened only when a handler reads the body;
  - an app and its container no longer reference each other in a cycle (the container holds the app through a
    `WeakReference`), so dropping an app frees it at once rather than when PHP's cycle collector gets to it;
  - a static route no longer compiles a regex it never uses, and the route tables share what they can.
- **Hostile requests are a default, not a feature.** Slim's and Flight's body parsers decode whatever they get,
  without a size or depth limit, and treat a malformed body as no body. Flight also honours
  `X-HTTP-Method-Override` out of the box. Plumber's `JsonBodyParser` refuses all of those by default (see
  [security](/reference/security)).

- **`php -S` closes every connection.** The built-in server answers each request with `Connection: close`, so a
  load test opens a new TCP connection per request, and within seconds macOS runs out of ephemeral ports
  (`Can't assign requested address`). Whichever framework is fastest fails first. An early version of this page
  measured over `php -S` and blamed the framework; HTTP is measured on FrankenPHP, with keep-alive, for that
  reason.
- **Above 16 connections, the server decides.** The connections group runs the server on 4 CPUs and the load
  generator on the other 2, next to a bare PHP script sending the same response (No framework). In worker
  mode, at 64 connections all three frameworks land close to that script: the server is the ceiling, not the
  framework. At 256 connections Slim stays ahead of the other two and even of the bare script, so the
  difference isn't framework code; why Slim queues better there is an open question. In classic mode the bare
  script falls behind the frameworks at 64+ connections, another sign that these rows measure FrankenPHP and
  the Docker VM more than PHP code. Those rows are shown but not tallied.
- **A real `$_SERVER` is big, and Plumber read all of it.** Under FrankenPHP, `$_SERVER` holds 52 entries,
  the container's environment variables among them; the first version of this benchmark set five. With the real
  one, Plumber's worker-mode requests got clearly slower and Flight's did not: Plumber walked every entry in PHP
  to find the few headers. It now picks them out with `preg_grep()`, and the tables use the real `$_SERVER`.
- **`Content-Length` and large bodies.** Plumber and Slim sent their responses without `Content-Length`, so the
  server streamed every body over 2 KiB chunked; Flight sets one. Plumber's `SapiEmitter` now sets it when it
  knows the length (see [the emitter](/guide/runtimes#the-emitter)), and these tables measure that version.
  It also wrote a response, and `JsonBodyParser` read a request, 8 KiB at a time, a call into the server for
  each piece: at 100 KB that gave Plumber the worst p99 of the three. A body of known size now goes in one call.
- **Reusing a Flight `Engine` grows its memory.** Serving every request from one `flight\Engine` with `start()`,
  as a worker loop does, kept memory from each request; Plumber's and Slim's stayed flat over the same requests.
  That is what the worker rows of the memory table show.
  Flight's own guidance for long-running servers may set it up differently.
- **Slim 4.16 and `static` closures on PHP 8.5.** Slim binds route closures to its container. PHP 8.5 warns when a
  `static` closure is bound ("Cannot bind an instance to a static closure"), and in this setup the request ended
  in a 500. The Slim app here uses non-static closures.

## Reproduce

```sh
cd bench/compare && composer install && composer install -d tools/phpbench && cd ../..
docker pull dunglas/frankenphp:1-php8.5 && docker pull ghcr.io/hatoo/oha:1.17.0
pnpm bench:compare     # resumable; runs security.php once, then every sample; refreshes the page after each
pnpm bench:instructions # instructions per request, a few minutes; builds a local image (the one above plus valgrind) first
```

`bench/compare/` is its own Composer project: Slim, Flight and PHP-DI next to Plumber from `packages/core`.
PHPBench sits in `tools/phpbench/`, outside the apps' autoloader, so the HTTP runs load nothing extra. Each
sample's raw result lands in `bench/compare/results/`; stop and start again at will, it resumes. Compare the three on
one machine, never across machines, and turn off macOS Low Power Mode first (the runner waits while it is on).

The instruction counts need Linux, so `bench/compare/instructions/run.php` runs them in Docker: the first run builds
the local image `plumber-bench-valgrind` (the FrankenPHP image above plus valgrind, about 30 MB of packages) and
writes `results/instructions.json`; `report.php` folds it into the page's data. Counts do not depend on load, so
the runs go in parallel (`--jobs`), but not beside a timing run: they would take its CPUs. `--repeat` counts each
case several times; the page's spread comes from that.

<style scoped>
.legend .chip { margin-right: 12px; white-space: nowrap; }
.legend .gap { display: inline-block; width: 24px; }
.swatch {
  display: inline-block;
  width: 12px;
  height: 12px;
  margin-right: 5px;
  vertical-align: -1px;
  border-radius: 3px;
}
.tuned { opacity: .9; }
.gain { font-variant-numeric: tabular-nums; opacity: .8; }
/* The HTTP tables: six columns in a 640 px column. Tighter cells, and the figures under a number stay on one line. */
.cmp th, .cmp td { padding: 6px 7px; font-size: 13px; line-height: 1.35; }
.cmp th { font-size: 12px; }
.cmp td:first-child { min-width: 64px; }
.cmp small { font-size: 11px; white-space: nowrap; }
.cmp .swatch { width: 10px; height: 10px; margin-right: 3px; vertical-align: -1px; }
.runtime {
  margin-left: 6px;
  padding: 2px 10px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 6px;
}
.runtime.active {
  border-color: var(--vp-c-brand-1);
  color: var(--vp-c-brand-1);
}
</style>
