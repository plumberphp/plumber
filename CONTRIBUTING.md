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

The example app runs in Docker (`docker compose up`, see the [Docker guide](https://plumberphp.dev/guide/docker)).
The docs site is a pnpm project at the root, and the benchmarks feed its numbers:

```sh
pnpm install && pnpm docs:dev         # VitePress site: docs/ and packages/*/docs
pnpm bench                            # measure, never hand-type benchmark numbers
```

## Releases

- `tests.yml` runs the checks and the coverage floor on every push to `main` and every pull request, and (job `tls`)
  the database TLS tests against Docker servers.
- `docker.yml` builds the production image and starts it hardened (read-only, no capabilities) when the Dockerfile,
  `.dockerignore`, `docker/`, `example/` or a package's source changes.
- `split.yml` pushes each `packages/<name>` to its read-only repository `plumberphp/<name>` (branch on `main`, tags on `v*`).
- `release.yml` runs when a `v*` tag is pushed: the checks and the coverage floor again, then a GitHub release with notes generated from the conventional commits.
- Packagist reads tags from GitHub, so there is no publish step.

```sh
git tag -a v0.2.0 -m v0.2.0   # on an up-to-date main
git push origin v0.2.0
```

## Pull requests

- `composer check` passes, coverage stays at or above 98%.
- Conventional commit messages (`feat:`, `fix:`, `docs:` …): release notes are generated from them.
- Behaviour changes update the package's `docs/` and `skills/` (and core's guide pages in `docs/guide/`).
- Changes go to this monorepo; the `plumberphp/<name>` repositories are read-only splits.
