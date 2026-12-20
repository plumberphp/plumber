# AGENTS.md

Monorepo of the `plumberphp/*` packages: a strictly typed PHP 8.5 micro-framework for JSON APIs (`core`: its
own PSR-7/17 messages, PSR-15 middleware, a PSR-11 container, PSR-3 logging, `$app->extend()` for packages)
and its extensions (codegen, events, database, frankenphp, mcp, rabbitmq, redis). Everything else is `examples/` (each one self-contained, Docker
files included: `app/`, the showcase on a Composer path repository to `packages/`, built from the repository root;
`feed/` and `encryption/`, the code of two database pages, set up the same way; `starter/`, the template published
as `plumberphp/starter`, a standalone Packagist project that CI resolves against
`packages/` with `bin/starter-against-packages.sh`, shown on `/guide/deployment`), benchmarks (`bench/`) and the
docs site (`docs/`).

## Layout

- `packages/<name>/` is one Composer package `plumberphp/<name>`, namespace `Plumber\` (core) or
  `Plumber\<Name>\`: `src/`, `tests/`, `docs/` (served at `/<name>/`), `skills/<skill>/SKILL.md`,
  `composer.json`, `README.md`, `LICENSE`, `.gitattributes`.
- Each package is published from a read-only split (`.github/workflows/split.yml` →
  `github.com/plumberphp/<name>`). Never add a file a package needs outside its folder.
- Tooling lives at the root only: one `composer.json` (merged autoload, `replace` of every package), one
  `mago.toml`, one test config with a testsuite per package (plus `example`, for `examples/*/tests`). A
  new package adds its paths to all three, its name to `split.yml`'s matrix, its `SPLIT_KEY_<NAME>` to that file's
  `workflow_call` secrets and key `case()` and to `release.yml` (plus a `plumberphp/<name>` repo, a write deploy key
  and the `SPLIT_KEY_<NAME>` secret in the `release` environment, then the repo on Packagist), and its docs to
  `packages` in `docs/.vitepress/config.ts`.
- One version for all packages: inter-package constraints are `^<minor>` and every package's `extra.branch-
  alias.dev-main` names the same `<minor>.x-dev`; bump them together.

## Done means

`composer check` passes: root and per-package `composer validate --strict`, `mago format --check`,
`mago lint`, `mago analyze`, then Pest (`pest --test-directory=packages`, one `--testsuite` per package).
CI also enforces **98% line coverage** (`composer coverage`, needs pcov or Xdebug).

## Core invariants

- Core stays small. A feature that needs a PHP extension, a server or a dependency of its own is a
  package. A package depends on the narrowest thing: database doesn't require core.
- One type per file; types grouped by role inside each module: `Contract\` (interfaces), `Enum\`,
  `ValueObject\`, `Error\` (expected failures, returned in a `Result`), `Exception\` (thrown), `Internal\`
  (not public API).
- Expected failures are result-php `Result` values; defects throw. Narrow with `isOk()` / `isErr()`.
- Anything built once must be safe in FrankenPHP worker mode: no per-request state in long-lived objects.
- Global test helpers are prefixed with their package (`frankenphpCaptureServing`): all suites run in one
  process.
- A public API change updates, in the same change, the package's `docs/` and `skills/`, and core's
  `docs/guide/` pages that mention it.
- Deprecate a public API (post-1.0, when backward compatibility is owed) with the native
  `#[\Deprecated(message: 'use X', since: '<version>')]` attribute, never a `@deprecated` docblock: it warns
  callers' tooling at analysis time and emits `E_USER_DEPRECATED` at runtime. Keep the old entry point,
  delegating to the new one, until the next major removes it: a minor never removes public API
  (`docs/reference/versioning.md` is the promise).

## Docs site (VitePress → GitHub Pages, plumberphp.dev)

- pnpm project at the root: `pnpm install && pnpm docs:dev`. `pnpm docs:build` fails on dead links.
- The site documents the latest stable release: pushes to `main` and pull requests only build it, a stable `v*`
  tag deploys it. A README or other file that is live on push links a new page only once a release serves it.
- `srcDir` is the repository root: `docs/*` is served at `/`, `packages/<name>/docs/*` at `/<name>/`
  (`rewrites` in `docs/.vitepress/config.ts`). Write links by their served path (`/database/`,
  `/guide/worker-mode`), not relative to the source file. A page that moves keeps its old URL as a stub: add it to
  `redirects` in `config.ts`.
- Budgets (`php bin/docs-budget.php`, in docs.yml): at most 22,000 words in all, 1,500 per page; no typed ```php
  block over 15 lines. Longer code is imported from a tested example (`<<< @/examples/app/…#region{php}`,
  markers `// #region name` / `// #endregion name`); the cookbook (`docs/cookbook/`) is built that way.
- `/reference/api/<package>` is generated: `php bin/api-surface.php` after a public API change (docs.yml runs
  `--check`).
- Benchmark numbers come from `pnpm bench`, never typed by hand.
- Magic-move steps: `docs/.vitepress/theme/magic-move/<set>/*.php`, first line `// Label | caption`,
  tokenized at build time and never executed, so check them against the real API. Keep lines within 78
  characters: the pane doesn't scroll.
- Diagrams are archify: sources in `docs/diagrams/<name>.json`, output in `docs/public/diagrams/<name>.html`,
  embedded with `<ArchifyDiagram name="…">`. Source links are pinned to `meta.repository.revision`; after
  moving the code they point at, update the lines and the revision, then run archify's `finalize` again.
- Every page has a `description` in its frontmatter: `llms.txt` lists it next to the link.
- The blog (`docs/blog/<slug>.md`, `/blog/`) publishes between releases: a deploy lays main's posts over the
  release tag, a post is built only from its `publishedAt` on, and `.github/workflows/blog.yml` redeploys when one
  falls due. Posts follow the repo-only `plumber-blog` skill (art in `docs/media-src/blog/`, rendered by
  `node docs/media-src/blog/render.mjs`); they count against the page budget, not the total.

## Agent skills (`packages/*/skills/`)

Each ships in its package's Composer archive and is linked into `.claude/skills/` for this repository:
`plumber-php` (core, with `references/api.md`), `plumber-events`, `plumber-codegen`, `plumber-database`, `plumber-frankenphp`,
`plumber-mcp`, `plumber-rabbitmq`, `plumber-redis`. Keep them in sync with the API; run every changed code sample against the packages before
committing.

## Docs sync

After any change to `packages/*/src` (public API), `examples/` or a `composer.json` constraint, sync the docs with
the repo-only `plumber-docs-sync` skill (`.claude/skills/`), or delegate to the `docs-sync` agent
(`.claude/agents/`). Its gates run in seconds: `php .claude/skills/plumber-docs-sync/scripts/check-symbols.php`
(dead `Plumber\…` names in docs) and `…/stale-diagrams.php` (diagram source lines moved since their pinned
revision). A Stop hook asks for a sync when public API changed but no docs surface did.

## Commits and releases

Conventional commits with the package as scope (`feat(database):`, `fix(core):`, `docs:` …). A breaking change
also takes `!` after the scope (`feat(core)!:`) and a `BREAKING CHANGE:` footer that says what to change: the
release notes and `docs/guide/upgrading.md` are written from them. A pushed `v*` tag runs the checks, pushes the
tag to every split (Packagist picks it up from there), creates the GitHub release and, for a stable tag (no
hyphen), deploys the docs site from that tag; its version menu names the tag.
