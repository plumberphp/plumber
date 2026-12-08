# production-ready: harness plan

Goal: bring every `plumberphp/*` package to production quality. No known vulnerability, no memory growth in
worker mode, correct HTTP/PSR behaviour, fast hot paths, 98%+ coverage with meaningful tests, an API that a human
and a coding agent use correctly on the first try, and docs that are accurate, simple and full of runnable
examples.

The harness is `production-ready.js`, a saved Claude Code workflow: plain JavaScript that runs subagents
in a fixed order. The script decides the control flow, so no phase can be skipped by a model that decides it's
done.

## Model

**Fable 5.2 (`--model fable`)** runs the main session. Every subagent inherits it.

- Fable is the newest and most capable model, and this harness depends on deep code reading and adversarial
  checking.
- Effort is set per stage:
  - `high` for the finders, docs writers and media agent;
  - `xhigh` for the verifiers, fixers, gates, docs reviewers and critic;
  - `medium` for commits.
- Override per stage with `args.effort`, e.g. `{"find":"xhigh","verify":"max"}`.
- Opus 5.5 works too (`--model opus`) at lower cost; it isn't recommended when usage limits don't matter.

## Flow

```
Baseline gates (read-only)
  └─ for round in 1..maxRounds, until `dryRounds` rounds in a row confirm nothing:
       Find      one finder per package × dimension (+ repo files), pipelined into
       Verify    3 independent lenses per finding: REPRODUCE, REFUTE, COST; majority keeps it
       Fix       one test-first fixer per package (disjoint folders, in parallel), then repo-level
       Gate      composer check, coverage ≥98%, composer/pnpm audit, docs build, Fly image build;
                 repairs root causes, never weakens a check; still red → stop, nothing committed
       Commit    conventional commits by package
Docs     11 units (guides, ops, agents/skills, each package, READMEs): write, then a skeptical review
Media    up to 4 visuals: archify diagrams, shiki magic-move steps, optionally one Slidev deck
Gate + Commit
Critic   what is still unproven, returned as `nextFocus` for the next run
```

The six dimensions:

- **security:** hostile input, DoS, injection, information leaks, proxy spoofing, TLS, Docker, CI supply chain,
  audits.
- **worker-memory:** 10,000+ in-process requests with memory measured at checkpoints; state that outlives a
  request.
- **correctness:** PSR and HTTP semantics, `Result` discipline, edge cases.
- **performance:** hot paths only, before/after numbers from `bench/` or micro-benchmarks.
- **tests:** unpinned behaviour, weak assertions, flakiness.
- **api-dx:** naming, error messages that say how to fix the problem, consistency, skills that produce
  running code.

## Safety rails

- Run it in its own worktree (`--worktree`), so `main` is untouched until you merge.
- No push unless `"push": true`, and that pushes the worktree's branch, never with force. It never tags.
- A round whose gates stay red stops before committing, and the changes are left in the worktree.
- Tests, lint rules and thresholds may never be weakened. Throwaway scripts live in `/tmp`. No new runtime
  dependency without a written reason.
- Findings are deduplicated across rounds, so rejected ones don't come back and the loop converges.

## Parameters (`args`)

| Key | Default | Meaning |
|---|---|---|
| `packages` | `["core","database","events","frankenphp","mcp"]` | Packages to audit (`view` is parked) |
| `repo` | `true` | Also audit Dockerfile, compose, workflows, the examples, bench and docs tooling |
| `dimensions` | all six | Subset, e.g. `["security","worker-memory"]` |
| `maxRounds` / `dryRounds` | `3` / `1` | Loop bounds |
| `votes` | `3` | Lenses per finding (1–3) |
| `minSeverity` | `"low"` | Drop findings below this severity |
| `fix` | `true` | `false` runs an audit only and returns the confirmed findings |
| `docs` | `true` | Run the docs and media phases |
| `media` | `["archify","magic-move"]` | Add `"slidev"` to allow one deck |
| `commit` / `push` | `true` / `false` | |
| `focus` | `""` | Free text; paste the previous run's `nextFocus` |
| `effort` | see Model | Per-stage override |

## Scale

One round with every package and the repo files is 36 finders plus 3 verifiers per finding plus fixers and gates:
roughly 100–300 agents per run, 8 running at a time. Raise **Dynamic workflow size** in `/config`, because the
default guideline keeps workflows under 10 agents. A run takes hours; watch it with `/workflows`.

## After a run

1. Read the returned summary: confirmed findings per round, what was fixed or skipped, commits, and `nextFocus`.
2. `git log main..` in the worktree, then review, merge and push.
3. If `nextFocus` isn't empty, run again with `"focus"` set to it.
