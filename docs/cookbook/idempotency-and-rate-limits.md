---
description: "Make a retried POST run once with an Idempotency-Key, and cap each caller's requests per window with RateLimit headers and a 429."
---

# Idempotency and rate limits

A client whose POST timed out can't tell whether it ran. With an `Idempotency-Key` it retries safely: `Idempotent`
answers the retry with the first response instead of running it again. `Throttle` counts each caller's requests and
answers 429 past the limit. Both guard the `/v1` group:

<<< @/examples/app/bootstrap.php#v1{php}

<<< @/examples/app/src/Extension/Idempotency/Middleware/Idempotent.php#process{php}

<ArchifyDiagram name="idempotency" title="Idempotency-Key: one POST, however often it is sent" :height="560" />

The claim is an `INSERT` into `idempotency_keys`, whose primary key makes it atomic across workers. Keys are per API
key and kept for a day; a claim nobody finished within 60 seconds (a crashed worker) goes to the next retry.

<<< @/examples/app/src/Extension/RateLimit/Middleware/Throttle.php#process{php}

`Throttle` runs twice: in front of `Authenticate` it counts per client address, so wrong keys are limited too, and
behind it per key. The counters live in the database, or in Redis when `REDIS_URL` is set. The in-memory stores
count per worker: fine for tests only.

Full code: [`Idempotent.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Idempotency/Middleware/Idempotent.php),
[`PdoIdempotencyStore.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Idempotency/Store/PdoIdempotencyStore.php),
[`Throttle.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/RateLimit/Middleware/Throttle.php).
