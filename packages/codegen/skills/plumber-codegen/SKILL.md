---
name: plumber-codegen
description: Generates route-handler constants for Plumber PHP controllers with plumberphp/codegen. Use when writing $app->get()/post() routes with [Controller::class, 'method'], when a controller method was added, renamed or removed, or when setting up the generator in composer.json or CI.
metadata:
  author: Nandor Dudas
  version: '2026.12.12'
---

# plumber-codegen

`vendor/bin/plumber-codegen actions <source-dir> <target-dir> <namespace>` writes one class per controller whose
constants are the handlers of its public methods: `User::store` is `[UserController::class, 'store']`.
`composer require --dev plumberphp/codegen`. Guide: https://plumberphp.dev/codegen/

- Register routes with the constant (`$app->post('/users', User::store)`), not the `[class, 'method']` array.
- After adding, renaming or removing a controller method, run `composer dump-autoload` (a `post-autoload-dump`
  script runs the generator) or the command itself. Never edit generated files; they carry `@generated`.
- A `PostToolUse` hook can regenerate after every controller edit (setup in the guide); without it, regenerate yourself
  before using a new method's constant.
- `--check` writes nothing and exits 1 when the target is stale; use it in CI.
- A target that cannot be created, written or cleaned fails the run: exit 1, path and reason on stderr.
- Only public instance methods the class declares are generated; invokable controllers use `X::class`.
- Routes declared with `#[Route]` need no constants. To avoid naming every class in bootstrap, run
  `plumber-codegen routes <source-dir> <target-file>` and use
  `(require __DIR__ . '/src/Generated/routes.php')($app)`; it writes one `map()` per attribute (also valid inside
  `$app->group()`), rejects duplicate method+path, and needs no reflection at boot. Regenerate after adding or
  changing a `#[Route]`; `--check` in CI.
