---
name: plumber-docs-sync
description: Brings the Plumber PHP monorepo's docs in line with its code - package docs/, README.md, skills/, core's docs/guide and docs/reference, magic-move steps, archify diagrams and llms.txt descriptions. Use after any change to packages/*/src, examples/ or a composer.json constraint, before a release, when a doc sample or diagram looks stale, or when the user asks to sync, refresh, update or audit the docs.
---

# plumber-docs-sync

The code is the truth; docs describe it. Never change code to match a doc. A doc that contradicts code you
think is buggy: leave both, report it.

## 1. Scope

- Base: what the user named; else uncommitted work (`git diff HEAD`); else since the last tag
  (`git describe --tags --abbrev=0`). Full audit: every surface below, no base.
- Changed public API = diff lines in `packages/*/src/**` outside `Internal/` touching a `class`, `interface`,
  `enum`, `trait`, `function`, `const`, `case` or a public/protected signature, plus `composer.json` constraints.
  `git diff <base> -- ':(glob)packages/*/src/**' ':(exclude,glob)**/Internal/**' | grep -E '^[-+][[:space:]]*((final|abstract|readonly)[[:space:]]+)*((public|protected|class|interface|enum|trait)[[:space:]]|function[[:space:]]+[A-Za-z_]|case[[:space:]]+[A-Za-z_][A-Za-z0-9_]*[[:space:]]*[=;])'`
- For each changed name, find every mention: `grep -rn --exclude-dir={dist,cache} '<Name>' docs packages/*/docs packages/*/README.md packages/*/skills`.
  Grep the short name and the method (`->name(`, `::name(`), not only the FQCN.

## 2. Surfaces

| Changed | Update |
|---|---|
| `packages/core/src` | `docs/guide/*` that mention it, `docs/index.md`, `docs/reference/security.md` (trust/limits), `packages/core/README.md`, `packages/core/skills/plumber-php/SKILL.md` + `references/{api,testing}.md`, magic-move `home/`, `container/` |
| `packages/<p>/src` | `packages/<p>/docs/*.md`, `packages/<p>/README.md`, `packages/<p>/skills/plumber-<p>/SKILL.md`, `docs/guide/packages.md`, guide pages that mention it; database also magic-move `drivers/` |
| Removed / renamed / changed default | `docs/guide/upgrading.md` (old → new table for the next minor). Old names stay there on purpose |
| `examples/app/**` | `docs/cookbook/*` (its region imports), guide excerpts quoting it, diagrams sourcing it |
| Code a diagram links to | `docs/diagrams/<name>.json` source lines + `meta.repository.revision`, then archify `finalize` |
| New package | `AGENTS.md` skill list, `docs/.vitepress/config.ts` `packages`, `docs/guide/{packages,ai-agents,architecture}.md`, `plumber-php` skill's package list (description + body) |
| Benchmarks | nothing by hand: `pnpm bench` from main only |

Never edit `docs/.vitepress/{dist,cache}/` or `docs/public/diagrams/*.html` by hand.

## 3. Fast gates first (seconds, no reading)

```sh
php .claude/skills/plumber-docs-sync/scripts/check-symbols.php   # every Plumber\… name in docs still exists
php .claude/skills/plumber-docs-sync/scripts/stale-diagrams.php  # diagram source lines edited/shifted since pinned rev
```

Both exit 1 with `file:line` lists. Pass paths / diagram names to narrow them.

## 4. Edit rules

- Match the file's existing voice and density; change the smallest span that makes it true.
- Links by served path: `/database/`, `/guide/worker-mode`, never relative to the source file.
- Every page keeps a frontmatter `description` (it is the `llms.txt` entry): update it if the page's scope moved.
- Magic-move: `docs/.vitepress/theme/magic-move/<set>/*.php`, first line `// Label | caption`, lines ≤ 78 chars.
- Skills: keep the `description` trigger list accurate; bump `metadata.version` to today (`'YYYY.MM.DD'`) when
  the body changes. Skill and README samples must be copy-paste runnable.
- PHP literals ≥ 1000 use separators (`1_000`); SQL follows the `sql-style` skill.
- Diagrams: fix `sources[].line/end_line` from `stale-diagrams.php`'s "now" lines (re-read "edited" ones), set
  `meta.repository.revision` to `git rev-parse HEAD`, then with the `archify` skill:
  `node <archify>/bin/archify.mjs finalize <type> docs/diagrams/<n>.json docs/public/diagrams/<n>.html --repo-root . --quality <meta.quality_profile> --json`.
  Code must be committed first (the revision has to contain it); otherwise report the diagram as pending.

## 5. Verify

- Every changed PHP sample: paste it into a file in `mktemp -d`, `require '<repo>/vendor/autoload.php';`, run it
  (stub only what needs a server). Fragments: at least `php -l`. Magic-move: `php -l` each changed step.
- `php .claude/skills/plumber-docs-sync/scripts/check-symbols.php` → exit 0.
- `pnpm docs:build` (fails on dead links). `composer check` if anything under `examples/` or `packages/` changed.

## 6. Report

Per file: what changed and why (the code fact). Then: drift you left (and why), diagrams pending a commit,
doc-vs-code contradictions that look like code bugs. Commit only when asked: `docs(<pkg>): …`.
