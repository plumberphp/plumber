---
title: The retry that charged twice
description: "A payment POST times out, the client retries, the card is charged twice. How an Idempotency-Key and a rate limit make a retry safe to send."
publishedAt: 2026-12-20T12:00:00+01:00
tags: [idempotency, rate-limits, concurrency]
coverAlt: "Two pipes, the first send and its retry, join at a tee. The single pipe out runs through a copper-tagged valve, and one drop falls from its end."
references:
  - title: "The Idempotency-Key HTTP Header Field (IETF HTTPAPI draft)"
    url: https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/
    kind: spec
    note: "The header this post uses, the fingerprint of the request, and the 409 and 422 answers for a key in use or reused."
  - title: "RFC 9110, HTTP Semantics: 9.2.2. Idempotent Methods"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-9.2.2
    kind: rfc
    note: "Why a client may retry PUT and DELETE on its own, and why POST needs a key to be safe to send twice."
  - title: "RFC 9110, HTTP Semantics: 10.2.3. Retry-After"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-10.2.3
    kind: rfc
    note: "The delay a 409 or a 429 asks the client to wait before trying again."
  - title: "RFC 6585: 4. 429 Too Many Requests"
    url: https://www.rfc-editor.org/rfc/rfc6585#section-4
    kind: rfc
  - title: "RateLimit header fields for HTTP (IETF HTTPAPI draft)"
    url: https://datatracker.ietf.org/doc/draft-ietf-httpapi-ratelimit-headers/
    kind: spec
    note: "The RateLimit-Policy and RateLimit headers every answer carries."
  - title: "Stripe API: Idempotent requests"
    url: https://docs.stripe.com/api/idempotent_requests
    kind: docs
    note: "The payment API that made the pattern common: what is saved, for how long, and what a reused key returns."
  - title: "Implementing Stripe-like Idempotency Keys in Postgres"
    url: https://brandur.org/idempotency-keys
    kind: article
    note: "A long walk through keys, recovery points and atomic phases for work that spans several systems."
  - title: "Plumber PHP cookbook: Idempotency and rate limits"
    url: https://plumberphp.dev/cookbook/idempotency-and-rate-limits
    kind: docs
    note: "The recipe this post tells, with the tested middleware and store."
---

<llm-only>

# The retry that charged twice

</llm-only>

A customer taps "Pay". Your server charges the card, writes the order and sends back a 201, but the phone's 10-second
timeout fired a moment earlier. The app shows "Something went wrong", the customer taps again, and the server, which
has no idea this is the same payment, charges the card again.

## A timeout tells the client nothing

A client whose request timed out can't tell which of two things happened: the request never arrived, or it ran and
the answer was lost on the way back. From the client's side they look the same. Only the server knows, and without
help it can't tell a retry from a second payment.

<BlogImage id="the-retry-that-charged-twice/lost" alt="A timeline with two lanes, client and server. The client sends POST; the server charges the card and answers 201, but the answer is cut by the client's 10-second timeout. The client retries, and the server charges the card a second time." caption="The first charge went through; its answer didn't. The retry looks like a new payment." />

Telling clients not to retry doesn't help: networks drop answers, and a client that never retries loses payments
instead of doubling them. The fix is to let the client say "this is the same request as before", and have the server
answer it with what it answered the first time.

## Give the request a name

The client makes up a key once per operation, before the first attempt, and sends it with every attempt:

```http
POST /v1/users HTTP/1.1
Idempotency-Key: 0c4e7f52-91d8-4a7e-b6d3-2f1a8c9e5d04
```

The [Idempotency and rate limits](/cookbook/idempotency-and-rate-limits) recipe builds this as a middleware,
`Idempotent`, in the example app. There `POST /v1/users` stands in for the charge; the middleware doesn't care what the
handler does. It guards the whole `/v1` group, next to the rate limit this post gets to later:

<<< @/examples/app/bootstrap.php#v1{php}

Here is all of it. It only looks at `POST` and `PATCH` requests that carry the header; everything else passes through:

<<< @/examples/app/src/Extension/Idempotency/Middleware/Idempotent.php#process{php}

## What the server keeps

Each key gets a row in `idempotency_keys`: who sent it, the key, a fingerprint of the request, and, once the request has
run, the response's status, headers and body.

```sql
CREATE TABLE idempotency_keys (
    principal VARCHAR(100) NOT NULL,
    idempotency_key VARCHAR(255) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    status SMALLINT NULL,
    headers TEXT NULL,
    body MEDIUMTEXT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (principal, idempotency_key)
)
```

The primary key starts with `principal`, the API key's name. Keys are per caller: two clients that both pick `retry-1`
get two rows, and neither can read the other's response. That is also why `Idempotent` refuses to run without
`Authenticate` in front of it; a keyed request with no caller throws a `LogicException` instead of sharing keys across
clients.

A row is kept for a day (`KEEP_SECONDS = 86_400`). After that the key is free again, and the next claim deletes the old
row before taking it.

## The retry that comes too early

The timeout case has a twist: the retry often arrives while the first request is still running. The card is being
charged right now, and there is no response to replay yet.

So the store claims the key before the handler runs, with a plain `INSERT`. The primary key makes it atomic across
every worker: of two requests with the same key, one insert wins. The other reads the row, sees `status` still `NULL`,
and gets a `409 Conflict` with `Retry-After: 1`. No check-then-insert gap, the one that sold the same unit twice in
[Two buyers, one unit left](/blog/two-buyers-one-unit-left).

<BlogImage id="the-retry-that-charged-twice/keyed" alt="A timeline with three lanes: client, the idempotency_keys row and the server. The first POST inserts the row with no status and the server starts charging. The retry, with the same key, finds the row unfinished and gets 409 with Retry-After 1. The first request finishes and stores 201. The next retry gets the stored 201 back with Idempotent-Replayed: true. The card is charged once." caption="One INSERT wins the key. A retry during the run waits; a retry after it gets the stored answer." />

Press play for the guided walk, both sends step by step:

<ArchifyDiagram name="blog/the-retry-that-charged-twice/idempotency.story" title="Idempotency-Key: the first send runs, every retry gets its answer" :height="560" />

When the first request finishes, `complete()` writes its status, headers and body into the row. From then on every
retry with that key gets those exact bytes back, `Location` header included, plus `Idempotent-Replayed: true` so the
client can tell. The handler doesn't run again. The example's tests send the same create twice and get one user, two
identical 201s, and the header on the second.

## Same key, another request

A key belongs to one request. The fingerprint is a SHA-256 of the method, the path and the body, byte for byte:

```php
$fingerprint = hash('sha256', "{$request->getMethod()} {$request->getUri()->getPath()}\n{$request->getBody()}");
```

A key that comes back with a different body is a client bug: maybe it reused one key for every payment, maybe it
changed the amount. Replaying the first response would tell the client that its new request succeeded when it never
ran, so `Idempotent` answers `422` with "This Idempotency-Key was sent with another request". A key over 255 characters
gets a `400`.

"Byte for byte" is literal. A client that re-serializes its JSON for the retry, with the fields in another order, sends
another request as far as the server can tell. Build the body once, keep it with the key, send the same bytes again.

## Failures give the key back

Not every first attempt deserves to be replayed. If the handler throws, or answers 5xx, `Idempotent` calls `release()`,
which deletes the row, and the retry runs the request again. In the example, validation errors are thrown too, so a
client that fixes its body after a `422` can retry with the same key; the tests do exactly that and get a fresh 201.

That has a consequence for the handler: a 5xx must mean nothing happened. If it charges the card and then fails to save
the order, the retry charges again. Keep the work behind a key all-or-nothing, in one transaction, or move the outside
call to the end.

A worker that dies mid-request (a fatal error, a restart) never gets to release its key. Its row stays unfinished, and
every retry would get a 409 for a day. So a claim has a lease: `LEASE_SECONDS = 60`. A claim nobody finished within a
minute is deleted by the next retry, which takes the key over.

## The rate limit next to it

Retries have a cost of their own. A client stuck in a loop, with no backoff, retrying every 50 milliseconds, is load
your server pays for even when every answer is a cheap replay. So the `/v1` group has a second guard, `Throttle`, in it
twice:

<<< @/examples/app/src/Extension/RateLimit/Middleware/Throttle.php#process{php}

It counts requests per caller in a fixed window, 120 a minute by default (`RATE_LIMIT` changes it). Every answer
carries `RateLimit-Policy` and `RateLimit` headers: the quota, what is left and the seconds until the window resets.
Past the limit it answers `429` with `Retry-After` set to that same number of seconds.

<BlogImage id="the-retry-that-charged-twice/pipeline" alt="The /v1 group drawn as one pipe with five valves before the controller: Throttle by address, Authenticate, Throttle by key, RequireScope and Idempotent. Each has a drain below it with the status it can answer: 429, 401, 429, 403, and 409 or 422. Idempotent also sends stored responses straight back as replays." caption="The /v1 group in order (JsonApiMiddleware, in front, not drawn). A 429 drains before Idempotent ever sees the key." />

The order matters, three times over:

- In front of `Authenticate`, `Throttle` counts per client address, so a client guessing API keys is limited too.
  Behind it, it counts per key.
- Both run before `Idempotent`, so a `429` never claims a key. After `Retry-After`, the same key runs the request as
  if the 429 had never happened.
- A replay still counts. A retry loop burns the caller's quota, which is what makes it stop.

The counters live in the `rate_limits` table, shared by every worker, or in Redis when `REDIS_URL` is set. The
in-memory stores in the example count per worker, which is fine in tests and wrong in production.

## What the client does

The server can only replay what the client lets it recognize:

- Make one key per operation, before the first attempt, and keep it with the request body.
- On a timeout or a lost connection, send the same key and the same bytes.
- On `409` or `429`, wait for `Retry-After`, then send them again.
- Treat `Idempotent-Replayed: true` as the first answer arriving late, not a second success.

## Where to go next

- [Idempotency and rate limits](/cookbook/idempotency-and-rate-limits): the recipe, with a diagram of every path a
  keyed request can take.
- The source: [`Idempotent.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Idempotency/Middleware/Idempotent.php),
  [`PdoIdempotencyStore.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Idempotency/Store/PdoIdempotencyStore.php),
  [`Throttle.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/RateLimit/Middleware/Throttle.php)
  and [their tests](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Feature/ApiPatternsTest.php).
