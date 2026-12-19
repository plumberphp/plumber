---
description: "Send a resource's version as its ETag, answer an unchanged read with a 304, and refuse an update that doesn't name the current version."
---

# HTTP caching

Send each resource's version as its `ETag`. A read that names it in `If-None-Match` gets a 304 and no body:

<<< @/examples/app/src/Http/Controller/UserResourceController.php#show{php}

An update must name it in `If-Match`: 428 without one, 412 when another write came first.

<<< @/examples/app/src/Http/Controller/UserResourceController.php#preconditions{php}

The `UPDATE` checks the version and writes in one statement, so of two workers that read the same version, only one
wins:

<<< @/examples/app/src/User/Repository/PdoUserRepository.php#update{php}

- Every write raises the `version` column, so the tag costs no rendering. Without such a column, hash the body:
  the 304 still saves the transfer.
- After a 412 the client fetches again, reapplies its change and retries with the new tag.
- Content that changes while it downloads takes a weak tag and `Last-Modified`: see
  [Stream a large feed](/cookbook/stream-a-large-feed).

Full code: [`UserResourceController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/UserResourceController.php),
[`PdoUserRepository.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Repository/PdoUserRepository.php).
