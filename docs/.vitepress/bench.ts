// Benchmark results the site renders, from two machines:
// - the deploy: `pnpm bench` (bench/*.php --json) runs before every build, so these always measure the deployed
//   code, on whichever CPU GitHub's runner has;
// - the reference machine: `pnpm bench:local` (bench/reference.sh), committed, so these stay comparable from one
//   deploy to the next but describe the commit they were run on.
import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

export interface Environment {
  php: string
  cpu: string
  os: string
  commit?: string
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

export interface Machines {
  deploy: Bench | null
  reference: Bench | null
  /** true when packages/core/src/ or bench/ changed after the reference commit; null when git cannot tell */
  referenceStale: boolean | null
  /** machineLabel() of each, for pages, which cannot import this Node-only module */
  labels: { deploy: string | null; reference: string | null }
}

const files = (dir: string): string[] =>
  ['dispatch', 'router'].map(name => fileURLToPath(new URL(`./${dir}/${name}.json`, import.meta.url)))

export const benchFiles = [...files('bench'), ...files('bench-reference')]

function read(dir: string): Bench | null {
  const paths = files(dir)
  if (!paths.every(existsSync)) {
    return null
  }

  const [dispatch, router] = paths.map(file => JSON.parse(readFileSync(file, 'utf8')))

  return { dispatch, router }
}

/** null until `pnpm bench` has run: pages then say so instead of showing a stale number. */
export function readBench(): Bench | null {
  return read('bench')
}

function stale(commit: string | undefined): boolean | null {
  if (!commit) {
    return null
  }

  try {
    const changed = execFileSync('git', ['diff', '--name-only', commit, 'HEAD', '--', 'packages/core/src', 'bench'], {
      cwd: fileURLToPath(new URL('../..', import.meta.url)),
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    })

    return changed.trim() !== ''
  }
  catch {
    return null
  }
}

export function readMachines(): Machines {
  const deploy = readBench()
  const reference = read('bench-reference')

  return {
    deploy,
    reference,
    referenceStale: reference ? stale(reference.dispatch.environment.commit) : null,
    labels: {
      deploy: deploy ? machineLabel(deploy.dispatch.environment) : null,
      reference: reference ? machineLabel(reference.dispatch.environment) : null,
    },
  }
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

/** "AMD EPYC 7763, Linux, PHP 8.5.13": what a column of numbers was measured on. */
export function machineLabel(environment: Environment): string {
  return `${cpuName(environment)}, ${environment.os === 'Darwin' ? 'macOS' : environment.os}, PHP ${environment.php}`
}

/** Worker-mode cost of a whole request, in µs: the /hello row. */
export function workerUs(bench: Bench): number {
  return bench.dispatch.rows.find(row => row.mode === 'worker' && row.path === '/hello')?.us ?? Number.NaN
}
