<script setup>
// Plumber, Slim and Flight, read from bench/compare/results at build time (compare.data.ts).
import { data } from './compare.data'
import BenchChart from './BenchChart.vue'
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

<template>
<p v-if="!data">No comparison results in this build: run <code>pnpm bench:compare</code>.</p>
<template v-else>

<div v-if="!progress.complete" class="custom-block warning"><p class="custom-block-title">Measuring</p><p>{{ fmt(progress.done) }} of {{ fmt(progress.total) }} samples ({{ pct }}%, pass {{ progress.pass }} of {{ env.passes }}), last at {{ progress.updatedAt }}. Medians settle as passes complete; the page refreshes on its own in <code>pnpm docs:dev</code>.</p></div>

<p><strong>Measured on</strong> {{ env.cpu }} ({{ env.os === 'Darwin' ? 'macOS' : env.os }}), PHP {{ env.php }} CLI with opcache {{ env.opcache ? 'on' : 'off' }}
and JIT {{ env.jit ? 'on' : 'off' }} in-process; {{ env.http.server }}, {{ env.http.php }}, for HTTP. Versions:
{{ env.versions.plumber }}; {{ env.versions.slim }}; {{ env.versions.flight }}.</p>

<template v-for="mode in ['worker', 'classic']" :key="mode">
<h3 :id="`in-process-${mode}`">In-process, {{ mode }} mode</h3>
<p>{{ mode === 'worker' ? 'One booted app, reused for every request.' : 'The app is built for every request.' }} Lower is better.</p>
<ClientOnly>
<BenchChart :labels="inprocRows(mode).map(r => r.key)" :series="series(inprocRows(mode), 'us')" unit="µs per request" :height="360" />
</ClientOnly>
<table>
  <thead><tr><th>Scenario</th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">Plumber vs best</th></tr></thead>
  <tbody>
    <tr v-for="row in inprocRows(mode)" :key="row.key">
      <td>{{ row.key }}</td>
      <td v-for="fw in fws" :key="fw" style="text-align: right" :style="{ fontWeight: best(row, 'us', true) === fw ? 700 : 400 }" :title="row.by[fw]?.error">{{ row.by[fw]?.error ? 'failed' : row.by[fw] ? `${row.by[fw].us.toFixed(2)} µs` : '…' }}</td>
      <td style="text-align: right">{{ ratio(row, 'us', true) || (best(row, 'us', true) === 'plumber' ? 'best' : '') }}</td>
    </tr>
  </tbody>
</table>
</template>

<h4 id="boot-cost-and-footprint">Boot cost and footprint</h4>
<p>Building the app alone, and the PHP files one <code>hello</code> request loads.</p>
<table>
  <thead><tr><th></th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th></tr></thead>
  <tbody>
    <tr><td>Build the app</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ hello(fw, 'classic')?.bootUs != null ? `${hello(fw, 'classic').bootUs.toFixed(1)} µs` : '…' }}</td></tr>
    <tr><td>PHP files loaded</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ hello(fw)?.files ?? '…' }}</td></tr>
  </tbody>
</table>

<template v-if="insn">
<h3 id="instructions-per-request">Instructions per request</h3>
<p>CPU instructions for one request, counted with valgrind on Linux (<code>bench/compare/instructions/</code>), opcache on and JIT off. It is not time: cache and memory stalls do not show. Lower is better; the hatched figure is the tuned setup. The same case counted again differs by under {{ Math.max(0.01, Math.ceil(insn.maxSpreadPct * 100) / 100) }}%.</p>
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

<h3 id="memory">Memory</h3>
<p>Peak memory above PHPBench's own, lower is better. Worker rows serve many requests from one app, so memory kept per request shows up; classic rows are one build and one request.</p>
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

<h3 id="over-http">Over HTTP</h3>

<div v-if="anyTuned" class="legend">
  <p>
    <strong>Default</strong> <span v-for="fw in fws" :key="fw" class="chip"><i class="swatch" :style="{ background: colors[fw] }" />{{ names[fw] }}</span>
    <span class="gap" />
    <strong>Tuned</strong> <span v-for="fw in fws" :key="fw" class="chip"><i class="swatch" :style="hatchStyle(fw)" />{{ names[fw] }}</span>
  </p>
  <p><small>A hatched, darker bar and a third line in the cell show the tuned setup next to the default one. The "Plumber vs best" column compares the default setups; the tuned gap is the labelled line under it. Every knob is listed under <a href="#the-tuned-setup">the tuned setup</a>.</small></p>
</div>

<p v-if="env.noise && Object.keys(env.noise.cases).length"><small><strong>tie</strong>: the gap in "Plumber vs best" is inside the noise floor, how far two runs of the same Plumber app differ here (typically ±{{ env.noise.global.worker }}% in worker mode, ±{{ env.noise.global.classic }}% in classic). <strong>server x µs</strong> is the median time inside FrankenPHP from receiving the request to the end of the response, including any wait for a free PHP thread.</small></p>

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

<h3 id="the-tuned-setup">The tuned setup</h3>
<p v-if="!env.tuning">Not measured in this build.</p>
<template v-else>
<p>What "tuned" means and why for each knob. Every tuned sample is checked against the same exact response as a default one, so a knob that changed an answer would show as a failure. {{ env.tuning.cases.length }} cases are measured tuned, in both modes.</p>
<template v-for="[key, title] in [['php', 'PHP, the same for all three'], ['plumber', 'Plumber'], ['slim', 'Slim'], ['flight', 'Flight']]" :key="key">

<h4 :id="`tuned-${key}`">{{ title }}</h4>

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

<h3 id="hostile-requests">Hostile requests</h3>
<p>The same requests sent to each app over HTTP in worker mode, as configured for the benchmark: production settings, the JSON body parser each documents. A check is <strong>safe</strong> when the answer is the one an API should give.</p>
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
</template>

<h3 id="failures">Failures</h3>
<p>Every sample that did not get the expected answer for every request, as measured. None is retried away.</p>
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

<h3 id="tally">Tally</h3>
<p>Rows won, counted from the tables above. Long requests and 64+ connections are left out, since the wait and the server decide those. A win by a hair is still a win here: over HTTP most rows are within the spread between runs.</p>
<table>
  <thead><tr><th></th><th v-for="fw in fws" :key="fw" style="text-align: right">{{ names[fw] }}</th><th style="text-align: right">none</th><th style="text-align: right">Rows</th></tr></thead>
  <tbody>
    <tr v-for="(entry, title) in wins" :key="title"><td>{{ title }}</td><td v-for="fw in fws" :key="fw" style="text-align: right">{{ entry[0][fw] }}</td><td style="text-align: right">{{ entry[0].none }}</td><td style="text-align: right">{{ entry[1] }}</td></tr>
  </tbody>
</table>

<h3 id="verdict">Verdict</h3>
<ul>
  <li><strong>In-process</strong>, Plumber is fastest in {{ wins['In-process, worker'][0].plumber }} of {{ wins['In-process, worker'][1] }} worker-mode rows and {{ wins['In-process, classic'][0].plumber }} of {{ wins['In-process, classic'][1] }} classic ones. Its routing cost stays flat as routes are added, where Flight tries routes one by one.</li>
  <li><strong>Memory</strong>: Plumber takes the least in {{ memWins.plumber }} of {{ memWins.rows }} rows of the memory table. Flight's worker rows grow with every request served; Plumber's and Slim's don't.</li>
  <li><strong>Over HTTP in worker mode</strong>, Plumber's median throughput is {{ pctOf('worker', 'flight') }} of Flight's and {{ pctOf('worker', 'slim') }} of Slim's.</li>
  <li><strong>Over HTTP in classic mode</strong> (php-fpm shape), Plumber's median is {{ pctOf('classic', 'flight') }} of Flight's and {{ pctOf('classic', 'slim') }} of Slim's. Every request loads the framework's classes again, and Flight loads the fewest (the PHP files row above).</li>
  <li><strong>Hostile requests</strong>: Plumber answers {{ safeCount('plumber') }} of {{ securityRows.length }} safely, Slim {{ safeCount('slim') }}, Flight {{ safeCount('flight') }}.</li>
  <li><strong>Long requests</strong> (a 5 ms wait) erase the differences: all three serve the same.</li>
</ul>

</template>
</template>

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