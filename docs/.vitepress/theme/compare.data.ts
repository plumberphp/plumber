import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

export type Framework = 'plumber' | 'slim' | 'flight'

/** A failed case is a result too: how many runs failed, what the client saw, and how many requests still got the right answer. */
export interface Failure {
  failedRuns?: number
  error?: string
  successPct?: number
}

export interface InprocRow extends Failure {
  fw: Framework
  scenario: string
  mode: 'worker' | 'classic'
  us: number | null
  rps: number | null
  bootUs: number | null
  peakKb: number | null
  files: number | null
  spreadPct: number | null
  /** PHPBench's relative standard deviation between the iterations of one sample, in percent. */
  rstdev?: number | null
  samples: number
}

export interface HttpRow extends Failure {
  /** raw: no framework, the server's own ceiling (the connections group only). */
  fw: Framework | 'raw'
  /** worker-tuned and classic-tuned: the same case with each framework's best setup (bench/compare/src/Tuning.php). */
  runtime: 'worker' | 'classic' | 'worker-tuned' | 'classic-tuned'
  group: string
  label: string
  case: string
  c: number
  n: number
  rps: number | null
  p50ms: number | null
  p99ms: number | null
  spreadPct: number | null
  /** Worker only: median µs per request inside the worker (bench/compare/src/Stats.php). */
  serverUs?: number | null
  samples: number
}

/** One hostile request (bench/compare/security.php) and what each framework answered. */
export interface SecurityCheck {
  label: string
  why: string
}

export interface SecurityResult {
  fw: Framework
  check: string
  safe: boolean
  status: number
  ms: number
  excerpt: string
}

/** Instructions per request (bench/compare/instructions/run.php): one row per framework, scenario, mode and setup. */
export interface InstructionRow {
  fw: Framework
  scenario: string
  mode: 'worker' | 'classic'
  tuned: boolean
  ir: number | null
  /** How far apart the repeats of this figure lie, in percent. */
  spreadPct?: number
  error?: string
}

export interface Instructions {
  method: string
  image: string
  php: string
  n: number
  repeat: number
  maxSpreadPct: number
  at: string
  rows: InstructionRow[]
}

export interface Compare {
  environment: {
    php: string
    cpu: string
    os: string
    commit?: string
    opcache: boolean
    jit: boolean
    measuredAt: string
    versions: Record<Framework, string>
    inproc?: string
    passes: number
    /** The "best setup": the knobs per framework (php is shared), a note where there are none, and the cases measured. */
    /** The A/A noise floor in percent of requests per second, per "runtime|case" and per runtime for cases with no pair. */
    noise?: { cases: Record<string, number>; global: Record<'worker' | 'classic', number>; method: string }
    tuning?: {
      knobs: Record<'php' | Framework, { knob: string; why: string; source: string }[]>
      notes: Partial<Record<Framework, string>>
      considered: Record<Framework, { item: string; verdict: string; why: string; source: string }[]>
      cases: string[]
    }
    http: { server: string; php: string | null; client: string }
  }
  progress: { done: number; total: number; failed: number; pass: number; complete: boolean; updatedAt: string | null }
  inproc: InprocRow[]
  http: HttpRow[]
  security: { checks: Record<string, SecurityCheck>; results: SecurityResult[]; at: string } | null
  /** Absent until `pnpm bench:instructions` has run. */
  instructions?: Instructions | null
}

declare const data: Compare | null
export { data }

// Written by bench/compare/report.php (`pnpm bench:compare`), committed, never typed into a page.
const file = fileURLToPath(new URL('../bench-reference/compare.json', import.meta.url))

export default {
  watch: [file],
  load: (): Compare | null => (existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) as Compare : null),
}
