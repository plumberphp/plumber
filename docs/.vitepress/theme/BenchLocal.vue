<script setup>
// The in-process benchmark tables (bench/router.php, bench/dispatch.php), read from the bench JSON at build time.
import { computed } from 'vue'
import { data as machines } from './bench.data'

const props = defineProps({ part: { type: String, required: true } }) // env, router or dispatch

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

<template>
  <div v-if="props.part === 'env'">
    <p v-if="env"><strong>Deploy:</strong> {{ env.cpu }} ({{ env.os }}), PHP {{ env.php }} CLI, opcache {{ env.opcache ? 'on' : 'off' }}, JIT {{ env.jit ? 'on' : 'off' }}; measured {{ env.measuredAt }}.</p>
    <p v-else>No benchmark results in this build: run <code>pnpm bench</code> at the repository root.</p>
    <p v-if="refEnv"><strong>Reference machine:</strong> {{ refEnv.cpu }} ({{ refEnv.os === 'Darwin' ? 'macOS' : refEnv.os }}), PHP {{ refEnv.php }} CLI, opcache {{ refEnv.opcache ? 'on' : 'off' }}, JIT {{ refEnv.jit ? 'on' : 'off' }}; measured {{ refEnv.measuredAt }} on commit <code>{{ refEnv.commit }}</code>.<strong v-if="machines.referenceStale"> The source has changed since that commit, so these may not describe the current code.</strong></p>
  </div>

  <template v-else-if="props.part === 'router'">
    <template v-for="set in sets" :key="set.title">
      <p><strong>{{ set.title }}</strong> ({{ set.label }})</p>
      <table>
        <thead><tr><th>Lookup</th><th v-for="n in counts(set.bench)" :key="n" style="text-align: right">{{ n.toLocaleString('en-US') }} routes</th></tr></thead>
        <tbody>
          <tr v-for="[key, label] in cases" :key="key"><td>{{ label }}</td><td v-for="n in counts(set.bench)" :key="n" style="text-align: right">{{ routeUs(set.bench, key, n) }} µs</td></tr>
        </tbody>
      </table>
    </template>
  </template>

  <template v-else>
    <template v-for="set in sets" :key="set.title">
      <p><strong>{{ set.title }}</strong> ({{ set.label }})</p>
      <table>
        <thead><tr><th>Path</th><th style="text-align: right">worker</th><th style="text-align: right">classic</th></tr></thead>
        <tbody>
          <tr v-for="[path, note] in paths" :key="path"><td><code>{{ path }}</code>{{ note ? ` (${note})` : '' }}</td><td style="text-align: right">{{ cell(set.bench, 'worker', path) }}</td><td style="text-align: right">{{ cell(set.bench, 'classic', path) }}</td></tr>
        </tbody>
      </table>
    </template>
    <p v-if="bench">On <code>/hello</code>, worker mode is {{ speedup }}× faster than classic.</p>
  </template>
</template>
