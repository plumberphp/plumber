# Contributing

Issues and pull requests are welcome. For a larger change, open an issue first so we can agree on the API.
Core stays small: a feature that needs an extension or a dependency of its own (a database, a runtime)
belongs in a package like [plumberphp/database](https://github.com/plumberphp/plumber/tree/main/packages/database) or
[plumberphp/frankenphp](https://github.com/plumberphp/plumber/tree/main/packages/frankenphp).

## Development

Requires PHP 8.5 with pcov or Xdebug for the coverage gate.

```sh
composer install
composer fmt        # format with Mago
composer check      # validate → mago format --check → mago lint → mago analyze → Pest
composer coverage   # Pest with the 98% line-coverage floor CI enforces
```

The database drivers' TLS is tested against real TLS-only MariaDB and PostgreSQL containers, outside
`composer check`: `packages/database/tests/Tls/run.sh` (certificates from OpenSSL, steps in
[its README](packages/database/tests/Tls/README.md)).

The example app runs in Docker (`cd examples/app && docker compose up`, see the [Docker guide](https://plumberphp.dev/guide/docker)).
The docs site is a pnpm project at the root, and the benchmarks feed its numbers:

```sh
pnpm install && pnpm docs:dev         # VitePress site: docs/ and packages/*/docs
pnpm bench                            # measure, never hand-type benchmark numbers
```

## Releases

- `tests.yml` runs the checks and the coverage floor on every push to `main` and every pull request, and (job `tls`)
  the database TLS tests against Docker servers.
- `docker.yml` builds the example images and starts them hardened (read-only, no capabilities) when anything in
  `examples/` or a package's source changes.
- `split.yml` pushes each `packages/<name>` to its read-only repository `plumberphp/<name>` (the branch once `tests.yml` passed on a push to `main`, tags on `v*`); `examples/starter` goes to `plumberphp/starter` the same way. Each split's deploy key (`SPLIT_KEY_<NAME>`) belongs to the `release` environment, which only `main` and `v*` tags may deploy to, not to the repository, whose secrets a workflow on any branch can read.
- `release.yml` runs when a `v*` tag is pushed: the tagged commit must be on `main` and its minor must match the packages' branch alias (`bin/check-versions.php --tag`), every job of `tests.yml` runs again, then the tag goes to every split, then a GitHub release (notes from the conventional commits, `bin/release-notes.php`) and, for a stable tag, the docs site, built from that tag.
- `docs.yml` builds the docs site on pushes to `main` and on pull requests, and deploys it only when `release.yml` asks: the site documents the latest stable release, so a docs fix ships in a patch release.
- Packagist reads tags from GitHub, so there is no publish step.

`docker.yml` also checks that each image refuses a body over its limit unread (`bin/check-request-limits.sh`) and
leaves FrankenPHP room to add threads. Before a stable tag, run by hand what is too timing-sensitive for CI: start the
starter's image as `docker.yml` does, plus `--env GOMAXPROCS=1`, and run `bin/check-slow-clients.sh <url>`. 40
uploads at 1 KB/s must not stall `/up`.

What a patch, a minor and a major may change is on [Versioning](docs/reference/versioning.md). A tag with a hyphen
(`v1.1.0-RC1`) is a pre-release: GitHub doesn't mark it as the latest release and the docs site stays as it is.

```sh
git tag -a v1.0.1 -m v1.0.1   # on an up-to-date main
git push origin v1.0.1
```

## Pull requests

- `composer check` passes, coverage stays at or above 98%.
- Conventional commit messages with the package as scope (`feat(database):`, `fix(core):`, `docs:` …). A
  breaking change (see [Versioning](docs/reference/versioning.md)) also takes `!` after the scope and a
  `BREAKING CHANGE:` footer that says what to change; the release notes and the upgrading guide are written from
  them.
- Behaviour changes update the package's `docs/` and `skills/` (and core's guide pages in `docs/guide/`).
- Changes go to this monorepo; the `plumberphp/<name>` repositories are read-only splits.
