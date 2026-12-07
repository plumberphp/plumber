// Benchmark results the site renders, written by `pnpm bench` (bench/*.php --json). The docs deploy runs it
// before every build, so the published numbers always come from a measurement of the deployed code.
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

export interface Environment {
  php: string
  cpu: string
  os: string
  opcache: boolean
  jit: boolean
  measuredAt: string
}

export interface DispatchRow { mode: 'worker' | 'classic'; path: string; us: number; rps: number }
export interface RouterRow { routes: number; case: string; us: number }

export interface Bench {
  dispatch: { environment: Environment; rows: DispatchRow[] }
  router: { environment: Environment; rows: RouterRow[] }
}

export const benchFiles = ['dispatch', 'router'].map(name => fileURLToPath(new URL(`./bench/${name}.json`, import.meta.url)))

/** null until `pnpm bench` has run: pages then say so instead of showing a stale number. */
export function readBench(): Bench | null {
  if (!benchFiles.every(existsSync)) {
    return null
  }

  const [dispatch, router] = benchFiles.map(file => JSON.parse(readFileSync(file, 'utf8')))

  return { dispatch, router }
}

/**
 * The CPU the numbers were measured on, without trademark and core-count noise ("Intel Xeon 6975P-C"). Hosted CI
 * runners change CPU between deploys, so a number means little without it.
 */
export function cpuName(environment: Environment): string {
  return environment.cpu
    .replace(/\((?:R|TM)\)/gi, '')
    .replace(/\s+(?:\d+-Core Processor|CPU @ .*)$/i, '')
    .replace(/\s+/g, ' ')
    .trim()
}

/** Worker-mode cost of a whole request, in µs: the /hello row. */
export function workerUs(bench: Bench): number {
  return bench.dispatch.rows.find(row => row.mode === 'worker' && row.path === '/hello')?.us ?? Number.NaN
}
