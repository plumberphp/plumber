# AGENTS.md

`nandordudas/plumber-php` is a strictly typed PHP 8.5 micro-framework for JSON APIs: its own PSR-7/17
messages, PSR-15 middleware, a PSR-11 container, PSR-3 logging and PSR-14 events. The framework is `src/`.
Everything else is the example app (`example/`), Docker, benchmarks (`bench/`), the docs site (`docs/`)
and the agent skill (`skills/plumber-php`). Design rules live in `docs/guide/`.

## Done means

`composer check` passes: `composer validate --strict`, `mago format --check`, `mago lint`, `mago analyze`,
then Pest. CI also enforces **98% line coverage** (`composer coverage`, needs pcov or Xdebug).

## Core invariants

- Core stays small. A feature that needs a PHP extension, a server or a dependency of its own is a package:
  plumber-database, plumber-frankenphp, plumber-mcp (sibling repositories, same layout and tooling).
- One type per file; types grouped by role inside each module: `Contract\` (interfaces), `Enum\`,
  `ValueObject\`, `Error\` (expected failures, returned in a `Result`), `Exception\` (thrown), `Internal\`
  (not public API).
- Expected failures are result-php `Result` values; defects throw. Narrow with `isOk()` / `isErr()`.
- Anything built once must be safe in FrankenPHP worker mode: no per-request state in long-lived objects.
- Public API changes update the guide pages and `skills/plumber-php` in the same change.

## Docs site (`docs/`, VitePress → GitHub Pages)

- A separate pnpm project: `cd docs && pnpm install && pnpm dev`. `pnpm build` fails on dead links.
- Benchmark numbers come from `pnpm bench`, never typed by hand.
- Magic-move steps: `docs/.vitepress/theme/magic-move/<set>/*.php`, first line `// Label | caption`,
  tokenized at build time and never executed, so check them against the real API. Keep lines within 78
  characters: the pane doesn't scroll.
- Diagrams are archify: sources in `docs/diagrams/<name>.json`, output in `docs/public/diagrams/<name>.html`,
  embedded with `<ArchifyDiagram name="…">`. Source links are pinned to `meta.repository.revision`; after
  moving the code they point at, update the lines and the revision, then run archify's `finalize` again.
- Every page has a `description` in its frontmatter: `llms.txt` lists it next to the link.
- `.github/workflows/docs.yml` deploys on pushes to `main` that touch `docs/`.

## Agent skill (`skills/plumber-php`)

Ships in the Composer archive and is linked into `.claude/skills/` for this repository. Keep `SKILL.md`
and `references/` in sync with the API; run every changed code sample against the framework before
committing.

## Commits and releases

Conventional commits (`feat:`, `fix:`, `docs:` …): release notes are generated from them. A pushed `v*`
tag runs the checks and creates the GitHub release; Packagist picks the tag up from GitHub.
