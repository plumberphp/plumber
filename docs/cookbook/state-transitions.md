---
description: "Keep the allowed moves of a status field in one state machine definition, and write each move with a compare-and-set."
---

# State transitions

Write the moves a status may make as one definition, with
[nandordudas/state-machine](https://github.com/nandordudas/statemachine), instead of `if`s spread over handlers. A
user is `active`, `suspended` or `closed`; a suspension needs a reason:

<<< @/examples/app/src/User/Lifecycle/UserLifecycle.php#definition{php}

`apply()` runs a machine of its own for each call. Its write is the repository's compare-and-set on the user's
`version`, so a change that came first makes it lose instead of being overwritten:

<<< @/examples/app/src/User/Lifecycle/UserLifecycle.php#apply{php}

- `POST /v1/users/{id}/suspend` (or `reactivate`, `close`) with `If-Match` runs it. A move the status doesn't allow
  is a 409 (`A closed user can't reactivate.`), a refused guard a 422 with its code and reason, a lost race a 412.
- The definition holds no state, so it is built once per worker; `UserLifecycle::definition()->toMermaid()` draws
  it.

Full code: [`UserLifecycle.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Lifecycle/UserLifecycle.php),
[`UserResourceController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/UserResourceController.php).
