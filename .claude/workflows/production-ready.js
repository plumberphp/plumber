export const meta = {
  name: 'production-ready',
  description: 'Audit, verify, fix, test and document every plumberphp package until no confirmed issue is left',
  whenToUse: 'Bring the Plumber PHP monorepo to production quality: security, worker-mode memory safety, correctness, speed, tests, AI-friendly API and simple, accurate docs. See production-ready.md next to this file.',
  phases: [
    { title: 'Baseline', detail: 'run every gate once, record what is red before anything changes' },
    { title: 'Find', detail: 'one finder per dimension x package' },
    { title: 'Verify', detail: 'independent skeptics per finding, each with a different lens' },
    { title: 'Fix', detail: 'test-first fixes, one agent per package (disjoint folders)' },
    { title: 'Gate', detail: 'composer check, coverage, audit, docs build; repair until green' },
    { title: 'Commit', detail: 'conventional commits grouped by package' },
    { title: 'Docs', detail: 'accurate, simple pages with more examples; samples are executed' },
    { title: 'Media', detail: 'archify diagrams, magic-move steps, slides only where they clarify' },
    { title: 'Critic', detail: 'what is still missing; seeds the next run' },
  ],
}

// ---------------------------------------------------------------- parameters
const A = args || {}
const PACKAGES = A.packages || ['core', 'database', 'events', 'frankenphp', 'mcp']
const REPO_SCOPE = A.repo === false ? [] : ['repo'] // Dockerfile, compose, workflows, example apps, docs site tooling
const DIMENSION_KEYS = A.dimensions || ['security', 'worker-memory', 'correctness', 'performance', 'tests', 'api-dx']
const MAX_ROUNDS = A.maxRounds || 3
const DRY_ROUNDS = A.dryRounds || 1 // stop after this many rounds in a row with no confirmed finding
const VOTES = Math.min(Math.max(A.votes || 3, 1), 3)
const MIN_SEVERITY = A.minSeverity || 'low' // critical | high | medium | low
const FIX = A.fix !== false // false: audit only, return the confirmed findings
const DOCS = A.docs !== false
const MEDIA = A.media || ['archify', 'magic-move'] // add 'slidev' to allow a slide deck
const COMMIT = A.commit !== false
const PUSH = A.push === true // never on by default; tags are never created
const FOCUS = A.focus || '' // free text from the user or the previous run's critic

const SEVERITY_RANK = { critical: 0, high: 1, medium: 2, low: 3 }
const effort = (stage, fallback) => (A.effort && A.effort[stage]) || fallback

// ---------------------------------------------------------------- shared rules
const RULES = `
Repository: the Plumber PHP monorepo (AGENTS.md is the contract: core stays small, one type per file, expected
failures are Result values, defects throw, nothing per-request in long-lived objects, 98% coverage).
Hard rules for this task:
- Evidence over opinion: every claim cites file:line and, wherever possible, a command you ran and its output.
- Never weaken a test, a lint rule, a static-analysis setting or a coverage threshold to get green.
- Never touch git history (no rebase, reset --hard, force push, tag). Never read or print secrets.
- Throwaway scripts go under /tmp, never into the repository.
- Prefer deleting and simplifying over adding. No new runtime dependency without a written reason.
${FOCUS ? `Focus requested for this run: ${FOCUS}` : ''}`

const DIMENSIONS = {
  security: `SECURITY. Treat every request byte as hostile. Look for: header/URI/path-parameter/JSON/body parsing flaws,
oversized or deeply nested input (memory/CPU exhaustion), regex backtracking in the router, injection through the
database layer (identifiers, LIKE, LIMIT, driver DSN/env parsing), information leaks in error responses when debug is
off, client-address spoofing (trusted proxies), non-constant-time secret comparison, unsafe defaults, TLS settings that
silently downgrade, Docker image privileges, GitHub Actions supply chain (unpinned actions, token permissions),
\`composer audit\` / \`pnpm audit\` advisories. Prove each finding with a request, a script or a test that shows it.`,
  'worker-memory': `WORKER MODE AND MEMORY. The app is built once and serves many requests (FrankenPHP worker). Look for:
per-request state stored on long-lived objects (container singletons, middleware, router, statics, caches), unbounded
arrays/maps/static caches, closures capturing a request, WeakMap misuse, PDO connections or locks surviving a failed
request, output buffers or error handlers left behind, anything that differs between the 1st and the 10,000th request.
Measure: drive the real App in-process for N=10,000+ requests (vendor/autoload.php, a ServerRequest per iteration)
and report memory_get_usage(true) and object counts at checkpoints; a leak is a number that keeps growing.`,
  correctness: `CORRECTNESS AND STANDARDS. PSR-7/15/17/11/3/14 contracts (immutability, header case-insensitivity,
stream semantics), HTTP semantics (HEAD, 405 with Allow, 404 vs 501, 304/ETag, content negotiation claims), Result
usage (every Result consumed, error types narrowed with isOk()/isErr()), type strictness, edge cases at boundaries
(empty, max, unicode, percent-encoding, trailing slashes), exceptions vs Results used as AGENTS.md says.`,
  performance: `PERFORMANCE. Hot paths only: route compile/match, dispatch, middleware pipeline, container resolution,
message construction/withX copies, JSON encode/decode, database row hydration. Prove with numbers: bench/*.php or a
micro-benchmark under /tmp, before and after, same machine, several runs. Never trade clarity for <5% unless it is a
hot path; never regress another path.`,
  tests: `TESTS. Untested branches and error paths, missing negative tests, tests that pass for the wrong reason,
assertions too weak to catch a regression, flaky timing, and global helper names not prefixed with their package.
For each gap name the exact behaviour that is unpinned and the test that would pin it.`,
  'api-dx': `API CLARITY AND AI-FRIENDLINESS. The framework must be easy for a human and a coding agent to use correctly
on the first try: names that say what they do, one obvious way, error messages that say how to fix the problem,
consistent signatures across packages, no hidden magic, public vs Internal\\ boundaries respected, PHPDoc that adds
information (not noise). Cross-check the package's skills/*/SKILL.md and docs: does an agent following them produce
code that runs?`,
}

const scopeText = (scope) => scope === 'repo'
  ? 'SCOPE: repository-level files only: .github/workflows/, examples/ (each with its Dockerfile, compose and docker/), bench/, composer.json, package.json, docs/.vitepress/ (tooling, not page text).'
  : `SCOPE: packages/${scope}/ (src, tests, docs, skills, README, composer.json). Read other packages only to understand interactions.`

// ---------------------------------------------------------------- schemas
const FINDINGS = {
  type: 'object',
  properties: {
    findings: {
      type: 'array',
      items: {
        type: 'object',
        properties: {
          title: { type: 'string' },
          severity: { type: 'string', enum: ['critical', 'high', 'medium', 'low'] },
          file: { type: 'string' },
          line: { type: 'integer' },
          evidence: { type: 'string', description: 'what you read and ran, with output' },
          reproduction: { type: 'string', description: 'command, request or test that shows it' },
          fix: { type: 'string', description: 'smallest correct fix' },
        },
        required: ['title', 'severity', 'file', 'line', 'evidence', 'fix'],
      },
    },
  },
  required: ['findings'],
}
const VERDICT = {
  type: 'object',
  properties: {
    real: { type: 'boolean' },
    worthFixing: { type: 'boolean' },
    reason: { type: 'string' },
  },
  required: ['real', 'worthFixing', 'reason'],
}
const FIXED = {
  type: 'object',
  properties: {
    fixed: { type: 'array', items: { type: 'string' } },
    skipped: { type: 'array', items: { type: 'object', properties: { id: { type: 'string' }, reason: { type: 'string' } }, required: ['id', 'reason'] } },
    followUps: { type: 'array', items: { type: 'string' }, description: 'work outside your folder, for the repo/docs stages' },
    tests: { type: 'string', description: 'the test command you ran and its summary line' },
  },
  required: ['fixed', 'skipped', 'followUps', 'tests'],
}
const GATE = {
  type: 'object',
  properties: {
    green: { type: 'boolean' },
    results: { type: 'array', items: { type: 'object', properties: { step: { type: 'string' }, ok: { type: 'boolean' }, summary: { type: 'string' } }, required: ['step', 'ok', 'summary'] } },
    repaired: { type: 'array', items: { type: 'string' } },
  },
  required: ['green', 'results', 'repaired'],
}
const REPORT = {
  type: 'object',
  properties: { done: { type: 'array', items: { type: 'string' } }, notes: { type: 'string' } },
  required: ['done', 'notes'],
}
const CRITIC = {
  type: 'object',
  properties: { missing: { type: 'array', items: { type: 'string' } } },
  required: ['missing'],
}

const GATE_PROMPT = (repair) => `${RULES}
Run every gate from the repository root and report each one. In a fresh worktree vendor/ and node_modules/ are
missing: run \`composer install\` and \`pnpm install --frozen-lockfile\` first.
1. composer check
2. composer coverage (98% minimum). If no coverage driver (pcov/Xdebug) is installed locally, run it in a container:
   docker run --rm -u root -v "$PWD":/app -w /app serversideup/php:8.5-cli sh -c "install-php-extensions pcov >/dev/null && composer coverage"
3. composer audit and pnpm audit --prod
4. pnpm docs:build (fails on dead links)
5. examples/starter: docker compose build (the image must still build)
${repair
    ? 'If a gate is red, find the root cause and fix it (never by weakening a check), then rerun all gates. Up to 3 repair attempts.'
    : 'Do not change any file. This is the baseline: record what is red so later stages are not blamed for it.'}`

// ---------------------------------------------------------------- run
const report = { baseline: null, rounds: [], gates: [], commits: [], docs: [], media: null, critic: null }

phase('Baseline')
report.baseline = await agent(GATE_PROMPT(false), { label: 'baseline gates', schema: GATE, effort: effort('gate', 'high') })
log(`Baseline: ${report.baseline?.green ? 'green' : 'red: ' + (report.baseline?.results || []).filter(r => !r.ok).map(r => r.step).join(', ')}`)

const seen = new Set()
const key = (f) => `${f.scope}|${f.file}|${f.line}|${f.dimension}`
const followUps = []
let dry = 0

for (let round = 1; round <= MAX_ROUNDS && dry < DRY_ROUNDS; round++) {
  const units = [...PACKAGES, ...REPO_SCOPE].flatMap(scope => DIMENSION_KEYS.map(dimension => ({ scope, dimension })))
  log(`Round ${round}: ${units.length} finders`)

  // Find → verify, pipelined: a finding is judged as soon as its finder returns.
  const judged = await pipeline(
    units,
    (_, u) => agent(`${RULES}\n${DIMENSIONS[u.dimension]}\n${scopeText(u.scope)}
Report only real, specific problems you can point at. Already reported and judged (do not repeat): ${[...seen].filter(k => k.startsWith(u.scope + '|')).slice(0, 200).join('; ') || 'none'}.
An empty list is a valid answer.`, { label: `find:${u.scope}:${u.dimension}`, phase: 'Find', schema: FINDINGS, effort: effort('find', 'high') }),
    (res, u) => {
      const fresh = (res?.findings || [])
        .map(f => ({ ...f, scope: u.scope, dimension: u.dimension }))
        .filter(f => SEVERITY_RANK[f.severity] <= SEVERITY_RANK[MIN_SEVERITY])
        .filter(f => !seen.has(key(f)))
      fresh.forEach(f => seen.add(key(f)))
      const lenses = [
        'REPRODUCE: write and run the smallest script or test that demonstrates it. No reproduction, no confirmation (for docs/API findings: show the concrete misuse it causes).',
        'REFUTE: read the code paths end to end and look for the reason this is not a problem (a guard elsewhere, an invariant, a test that already pins it). Default to real=false if unsure.',
        'COST: assume it is real. Is fixing it worth the added code and risk, and would the proposed fix break or slow anything else?',
      ].slice(0, VOTES)
      return parallel(fresh.map(f => () => parallel(lenses.map((lens, i) => () =>
        agent(`${RULES}\nJudge this ${f.dimension} finding in ${f.scope} with one lens.\nLENS: ${lens}\nFINDING: ${JSON.stringify(f)}`,
          { label: `verify:${f.scope}:${f.file}:${f.line}:${i}`, phase: 'Verify', schema: VERDICT, effort: effort('verify', 'xhigh') })))
        .then(votes => {
          const v = votes.filter(Boolean)
          const yes = v.filter(x => x.real && x.worthFixing).length
          return { ...f, confirmed: yes >= Math.floor(lenses.length / 2) + 1, votes: v } // majority
        })))
    },
  )
  const confirmed = judged.filter(Boolean).flat().filter(f => f.confirmed)
    .sort((a, b) => SEVERITY_RANK[a.severity] - SEVERITY_RANK[b.severity])
  confirmed.forEach((f, i) => { f.id = `R${round}-${i + 1}` })
  log(`Round ${round}: ${confirmed.length} confirmed (${confirmed.filter(f => f.severity === 'critical' || f.severity === 'high').length} critical/high)`)
  const roundReport = { round, confirmed, fixes: [], gate: null }
  report.rounds.push(roundReport)

  if (!confirmed.length) { dry++; continue }
  dry = 0
  if (!FIX) continue

  // Fix: packages in parallel (disjoint folders), the repo scope afterwards (it may touch anything).
  const byScope = (s) => confirmed.filter(f => f.scope === s)
  const fixPrompt = (scope, items) => `${RULES}
Fix these confirmed findings, most severe first. ${scopeText(scope)}
${scope === 'repo' ? 'You may edit repository-level files and, for follow-ups listed below, any file.' : `Edit only packages/${scope}/; anything else goes into followUps.`}
For each finding: write a test that fails first (or a benchmark/measurement for performance), make the smallest
correct change, see the test pass. Run \`vendor/bin/pest --test-directory=packages --testsuite=${scope === 'repo' ? '<each affected>' : scope}\`
and \`vendor/bin/mago lint\`/\`mago analyze\` on what you touched. A public API change updates the package's docs/,
skills/ and the core guide pages that mention it, in the same change (AGENTS.md). Do not commit.
FINDINGS: ${JSON.stringify(items)}
${scope === 'repo' && followUps.length ? `FOLLOW-UPS from package fixers: ${JSON.stringify(followUps)}` : ''}`

  const pkgFixes = await parallel(PACKAGES.filter(p => byScope(p).length).map(p => () =>
    agent(fixPrompt(p, byScope(p)), { label: `fix:${p}`, phase: 'Fix', schema: FIXED, effort: effort('fix', 'xhigh') })
      .then(r => ({ scope: p, ...r }))))
  pkgFixes.filter(Boolean).forEach(r => followUps.push(...(r.followUps || [])))
  roundReport.fixes.push(...pkgFixes.filter(Boolean))
  if (REPO_SCOPE.length && (byScope('repo').length || followUps.length)) {
    const r = await agent(fixPrompt('repo', byScope('repo')), { label: 'fix:repo', phase: 'Fix', schema: FIXED, effort: effort('fix', 'xhigh') })
    if (r) { roundReport.fixes.push({ scope: 'repo', ...r }); followUps.length = 0; followUps.push(...(r.followUps || [])) }
  }

  phase('Gate')
  roundReport.gate = await agent(GATE_PROMPT(true), { label: `gate:round-${round}`, schema: GATE, effort: effort('gate', 'xhigh') })
  report.gates.push(roundReport.gate)
  if (!roundReport.gate?.green) {
    log(`Round ${round}: gates still red after repair. Stopping before commit; the working tree holds the changes.`)
    return report
  }

  if (COMMIT) {
    phase('Commit')
    report.commits.push(await agent(`${RULES}
Commit the working-tree changes as small conventional commits grouped by package and intent
(\`fix(core): …\`, \`perf(database): …\`, \`test(events): …\`, \`docs(mcp): …\`, \`chore: …\` for repo files). Each message
says what changed and why in plain words; findings fixed this round: ${JSON.stringify(confirmed.map(f => ({ id: f.id, scope: f.scope, title: f.title })))}.
${PUSH ? 'Then push the current branch (never force).' : 'Do not push.'} Never tag. Return the commits you made.`,
      { label: `commit:round-${round}`, schema: REPORT, effort: 'medium' }))
  }
}

if (dry >= DRY_ROUNDS) log(`Dry: ${DRY_ROUNDS} round(s) in a row with no confirmed finding.`)
else log(`Stopped after maxRounds=${MAX_ROUNDS}; later rounds may still find issues.`)

// ---------------------------------------------------------------- docs
if (DOCS && FIX) {
  const DOC_UNITS = [
    { name: 'home+getting-started', files: 'docs/index.md, docs/guide/getting-started.md, docs/guide/architecture.md' },
    { name: 'routing+handlers', files: 'docs/guide/routing.md, docs/guide/handlers.md, docs/guide/middleware.md' },
    { name: 'container+runtimes', files: 'docs/guide/container.md, docs/guide/runtimes.md, docs/guide/packages.md' },
    { name: 'examples', files: 'docs/guide/examples.md, docs/guide/recipes/*.md' },
    { name: 'ops', files: 'docs/guide/docker.md, docs/guide/deployment.md, docs/reference/security.md, docs/reference/benchmarks.md' },
    { name: 'agents', files: 'docs/guide/ai-agents.md, packages/*/skills/**, packages/core/skills/plumber-php/references/api.md' },
    ...PACKAGES.filter(p => p !== 'core').map(p => ({ name: p, files: `packages/${p}/docs/index.md, packages/${p}/README.md` })),
    { name: 'readmes', files: 'README.md, packages/core/README.md' },
  ]
  report.docs = await pipeline(
    DOC_UNITS,
    (_, u) => agent(`${RULES}
Rewrite where needed (edit only: ${u.files}) so each page is accurate to the code on this branch, simple, and easy
for a newcomer and a coding agent: one idea per paragraph, terms explained before use, no marketing, no hedging.
Add examples where a reader would otherwise guess: show more and more varied examples (a second use case, an
error path, a worker-mode pitfall), each one small and copy-pasteable. Run every PHP sample you add or change
against the packages (throwaway scripts under /tmp requiring vendor/autoload.php). Links use served paths
(/database/, /guide/runtimes); every page keeps a frontmatter description. Benchmark numbers are never typed by hand.`,
      { label: `docs:${u.name}`, phase: 'Docs', schema: REPORT, effort: effort('docs', 'high') }),
    (res, u) => agent(`${RULES}
Review the docs changes just made to ${u.files} (git diff) as a skeptical newcomer and as a coding agent that will
copy the samples. Fix what is still wrong, unclear or untested; revert additions that make a page harder to read.
Report what you changed.`, { label: `docs-review:${u.name}`, phase: 'Docs', schema: REPORT, effort: effort('verify', 'xhigh') })
      .then(r => ({ unit: u.name, write: res, review: r })),
  )

  if (MEDIA.length) {
    phase('Media')
    report.media = await agent(`${RULES}
Improve understanding with visuals, only where a picture or animation explains something prose cannot. Allowed: ${MEDIA.join(', ')}.
- archify: use the archify skill; sources in docs/diagrams/<name>.json, output docs/public/diagrams/<name>.html,
  embedded with <ArchifyDiagram name="…">; pin source links to meta.repository.revision and run finalize.
  Candidates: request lifecycle through middleware and the router; worker-mode boot-once/serve-many and what must
  not live across requests; Result flow from repository to HTTP answer; the Fly.io deployment.
- magic-move: docs/.vitepress/theme/magic-move/<set>/*.php, first line \`// Label | caption\`, lines ≤ 78 chars,
  checked against the real API (tokenized, never executed, so run an equivalent script under /tmp).
${MEDIA.includes('slidev') ? '- slidev: at most one deck (a 5-minute tour) under docs/slides/, built into the static site without breaking pnpm docs:build; pin its version; skip it if it cannot be wired cleanly.' : ''}
At most 4 new visuals. Each must build (pnpm docs:build) and be referenced from the page it explains.`,
      { label: 'media', schema: REPORT, effort: effort('docs', 'high') })
  }

  phase('Gate')
  const finalGate = await agent(GATE_PROMPT(true), { label: 'gate:docs', schema: GATE, effort: effort('gate', 'xhigh') })
  report.gates.push(finalGate)
  if (finalGate?.green && COMMIT) {
    phase('Commit')
    report.commits.push(await agent(`${RULES}
Commit the docs and media changes as small conventional commits (\`docs: …\`, \`docs(database): …\`).
${PUSH ? 'Then push the current branch (never force).' : 'Do not push.'} Never tag.`, { label: 'commit:docs', schema: REPORT, effort: 'medium' }))
  }
}

phase('Critic')
report.critic = await agent(`${RULES}
Completeness critic. This run covered packages ${PACKAGES.join(', ')}${REPO_SCOPE.length ? ' and the repository files' : ''},
dimensions ${DIMENSION_KEYS.join(', ')}, ${report.rounds.length} round(s). Confirmed per round:
${report.rounds.map(r => `round ${r.round}: ${r.confirmed.length}`).join('; ')}. Look at the code and docs as they are now.
What is still missing or unproven for a production release (a dimension not run, a claim nobody measured, a file
nobody read, a gate that never ran)? Each item one line, specific enough to pass as the next run's "focus".`,
  { label: 'critic', schema: CRITIC, effort: effort('verify', 'xhigh') })

return {
  baselineGreen: report.baseline?.green,
  rounds: report.rounds.map(r => ({
    round: r.round,
    confirmed: r.confirmed.map(f => `${f.id} [${f.severity}] ${f.scope}/${f.dimension}: ${f.title} (${f.file}:${f.line})`),
    fixed: r.fixes.flatMap(x => x.fixed || []),
    skipped: r.fixes.flatMap(x => x.skipped || []),
    gateGreen: r.gate?.green,
  })),
  commits: report.commits.filter(Boolean).flatMap(c => c.done),
  docs: (report.docs || []).filter(Boolean).map(d => d.unit),
  media: report.media?.done || [],
  nextFocus: report.critic?.missing || [],
}
