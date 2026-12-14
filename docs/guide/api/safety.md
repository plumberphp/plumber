---
description: "Respect\\Validation behind a Result, optimistic concurrency with ETag and If-Match, Idempotency-Key and rate limits."
---

# Validation, concurrency and limits

What keeps a public API correct under bad input, retries and heavy callers. This page is part of [API patterns](/guide/api-patterns), which has the pipeline and how to run the example app.

[[toc]]

## Validation with Respect\Validation

[Respect\Validation](https://github.com/Respect/Validation) describes the rules; a ten-line adapter makes
its outcome a `Result`, so a handler can't forget the failure:

```php
public static function rules(): Validator
{
    return v::key('name', v::named('Name', v::stringType()->lengthBetween(1, 100)))
        ->key('email', v::named('Email', v::stringType()->email()));
}

/** @return Result<self, InvalidInput> */
public static function fromInput(array $input): Result
{
    return Validation::check(self::rules(), $input)
        ->map(static fn(array $valid): self => new self($valid['name'], $valid['email']));
}
```

`Validation::check()` collects one message per failing key into `InvalidInput`, which both APIs render:
`/users` as `{"errors": {"email": "…"}}`, `/v1/users` as error objects whose pointer names the member.

## Optimistic concurrency: ETag and If-Match

Every user carries a `version`, raised by each write, and sent as the `ETag`. A GET with a matching
`If-None-Match` gets a 304 and no body. A `PATCH` needs `If-Match` (428 without it) and writes only
while the version is still the one the client read:

```sql
UPDATE
  users
SET
  name = :name,
  email = :email,
  version = version + 1
WHERE 1=1
  AND id = :id
  AND version = :version
```

One statement checks and writes, so two workers can't both win. The loser gets 412 with the current
`ETag`: fetch again, reapply the change, retry.

## Idempotency-Key

A POST that times out leaves the client guessing: did it run? With an `Idempotency-Key` header
([IETF draft](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/)) it can
simply retry:

```bash
curl -X POST localhost:8080/v1/users -H 'Authorization: Bearer change-me' \
  -H 'Content-Type: application/vnd.api+json' -H 'Idempotency-Key: 6f1c…' \
  -d '{"data": {"type": "users", "attributes": {"name": "Ada", "email": "ada@example.com"}}}'
```

The first request claims the key: an `INSERT` into `idempotency_keys`, whose primary key makes the claim
atomic across workers. Then:

| The retry finds | Answer |
| --- | --- |
| the first response | that response again, with `Idempotent-Replayed: true` |
| the first request still running | 409 with `Retry-After`; after a 60 s lease the claim counts as abandoned (a crashed worker) and the retry takes it over |
| the key used with another body | 422 |
| the first request failed (threw or 5xx) | runs again: a failure frees the key |

Keys are per API key and expire after a day. Without the header, requests pass through unchanged.

<ArchifyDiagram name="idempotency" title="Idempotency-Key: one POST, however often it is sent" :height="560" />

## Rate limits

`Throttle` counts requests per caller in fixed windows, one row per caller in `rate_limits`: the API key behind
`Authenticate`, the client's address (`REMOTE_ADDR`) in front of it, so requests with a wrong key are limited too. The
order webhook is throttled by address the same way.

```sql
UPDATE
  rate_limits
SET
  hits = CASE WHEN window_start = :window THEN hits + 1 ELSE 1 END,
  window_start = :start
WHERE 1=1
  AND bucket = :bucket
```

The `UPDATE` counts atomically and restarts the count when a new window begins; the first hit inserts the
row. Every answer says where the client stands, past the limit a 429 says when to come back:

```http
HTTP/1.1 429 Too Many Requests
RateLimit-Policy: "default";q=120;w=60
RateLimit: "default";r=0;t=17
Retry-After: 17
```

Both stores have an in-memory twin (`USER_STORAGE=memory`) for tests. In memory, each worker counts on
its own: use the database ones as soon as more than one worker serves the API.
