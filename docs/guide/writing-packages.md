---
description: "Write a plumberphp package: depend on the narrowest thing, the extension class, worker-mode safety, tests, splitting and publishing."
---

# Writing a package

The first-party packages are small templates to copy: [database](https://github.com/plumberphp/plumber/tree/main/packages/database)
and [frankenphp](https://github.com/plumberphp/plumber/tree/main/packages/frankenphp).

- **Depend on the narrowest thing.** plumberphp/database doesn't require core at all; plumberphp/frankenphp
  requires core because it implements `RuntimeInterface`. Interfaces and the public classes below are
  safe to build on; anything marked `@internal` is not.
- **Own your namespace.** `Acme\Health\`, not a sub-namespace of `Plumber\`: that belongs to core and the
  first-party packages.
- **Keep core's rules.** Expected failures are `Result` errors, defects throw; one type per file; the
  first-party packages use Mago and Pest, run by `composer check` in CI.

A package's `composer.json` needs little: its own name and namespace, PHP 8.5 and the narrowest
`plumberphp/*` constraint. Use `^0.7`, the same minor as your core, because every first-party package
shares one version.

```json
{
  "name": "acme/plumber-health",
  "description": "A /health route for plumberphp/core",
  "license": "MIT",
  "type": "library",
  "require": {
    "php": "^8.5",
    "plumberphp/core": "^0.7"
  },
  "autoload": {
    "psr-4": { "Acme\\Health\\": "src/" }
  }
}
```

| Public building block | For |
| --- | --- |
| `Runtime\LastResort` | a runtime's per-request guard: logs what escapes the app, answers 500 |
| `Runtime\SapiEmitter` | sending a PSR-7 response through the SAPI |
| `Http\ServerRequestCreator` | building the request from the superglobals, lenient with client input |
| `Http\Factory\HttpFactory` | all six PSR-17 factories |

