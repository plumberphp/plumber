## What and why

<!-- Title: conventional commit with the package as scope, e.g. `fix(database): …`. It becomes the squash commit and the release note. -->

## Checklist

- [ ] `composer check` passes; coverage stays ≥ 98%
- [ ] Public API change: package `docs/`, `skills/` and core `docs/guide/` updated
- [ ] Safe in FrankenPHP worker mode (no per-request state in long-lived objects)
