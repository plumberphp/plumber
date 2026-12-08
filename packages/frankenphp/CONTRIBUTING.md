# Contributing

Issues and pull requests are welcome. For a larger change, open an issue first so we can agree on the API.
The documentation lives in [plumber-php's docs](https://github.com/nandordudas/plumber-php/tree/main/docs);
a behaviour change here updates it there.

## Development

Requires PHP 8.5 with pcov or Xdebug for the coverage gate.

```sh
composer install
composer fmt        # format with Mago
composer check      # validate → mago format --check → mago lint → mago analyze → Pest
composer coverage   # Pest with the 98% line-coverage floor CI enforces
```

## Releases

- `tests.yml` runs the checks and the coverage floor on every push to `main` and every pull request.
- `release.yml` runs when a `v*` tag is pushed: the checks again, then a GitHub release with notes generated from the conventional commits.
- Packagist reads tags from GitHub, so there is no publish step.

```sh
git tag -a v0.2.0 -m v0.2.0   # on an up-to-date main
git push origin v0.2.0
```

## Pull requests

- `composer check` passes, coverage stays at or above 98%.
- Conventional commit messages (`feat:`, `fix:`, `docs:` …): release notes are generated from them.
