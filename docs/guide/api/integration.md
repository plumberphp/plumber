---
description: "Health, tracing and API-key extensions, signed webhooks, and a lifecycle as a state machine."
---

# Extensions, webhooks and lifecycle

The pieces around the resource: extensions, outgoing webhooks and rules for a status field. This page is part of [API patterns](/guide/api-patterns), which has the pipeline and how to run the example app.

[[toc]]

## Extensions: health, tracing, API keys

Three `ExtensionInterface` classes in `examples/app/src/Extension`, each a few lines to register:

- `Health`: `GET /health/live` (the process answers) and `GET /health/ready` (every check passes, else
  503), as `application/health+json` with each check's time. A check is a class returning
  `Result<null, CheckFailed>`; `DatabaseCheck` runs `SELECT 1`. Point the liveness probe at `live` and the
  load balancer at `ready`.
- `Tracing`: reads a W3C `traceparent` (or starts a trace), puts a `TraceContext` on the request, and
  answers with `traceresponse` and `Server-Timing`. It is outer middleware, so errors are traced too. Send
  `$context->header()` as `traceparent` on your own outgoing calls.
- `ApiAuth`: `Authenticate` turns a Bearer key into a `Principal` (401 with a `WWW-Authenticate`
  challenge otherwise); `RequireScope` lets reads and writes need different scopes (403,
  `error="insufficient_scope"`). Keys are kept as SHA-256 hashes and found by the key, never by name.

## Signed webhooks

`Webhooks` signs and verifies [Standard Webhooks](https://www.standardwebhooks.com/): an HMAC-SHA256 over
`{webhook-id}.{webhook-timestamp}.{body}`, sent as `webhook-signature: v1,<base64>`, so any receiver with
a Standard Webhooks library can check it.

```bash
WEBHOOK_SECRET=whsec_$(openssl rand -base64 32)
WEBHOOK_URL=https://receiver.example/hooks   # optional: where user.registered goes
```

- Out: `SendUserWebhook` listens to `UserRegistered` and POSTs `{"type": "user.registered", "timestamp",
  "data"}`. A failed delivery is logged, never thrown: the user is registered either way.
- In: `POST /webhooks/inbound` passes only messages the secret signed within five minutes (400
  otherwise), compared with `hash_equals()`, over the raw body as it arrived. A message it has passed already (the same `webhook-id` and
  timestamp) is acknowledged with 204 and not handled again, so a retried delivery does the work once.

<ArchifyDiagram name="webhooks" title="Signed webhooks, out and in" :height="520" />

Delivery here happens inside the request. A webhook that must arrive belongs in an outbox table that a
worker sends and retries; the signing stays the same.

## A lifecycle as a state machine

A user is `active`, `suspended` or `closed`, and not every move is allowed. The rules live in one
[nandordudas/state-machine](https://github.com/nandordudas/statemachine) definition instead of `if`s
scattered over handlers:

```php
Definition::builder()
    ->initial(S::Active)
    ->states(...S::cases())
    ->transition(
        on(A::Suspend, S::Active, S::Suspended, guard: because(
            static fn(TransitionContext $c): bool => is_string($c->payload['reason'] ?? null)
                && trim($c->payload['reason']) !== '',
            'A suspension needs a reason.',
            code: 'reason_required',
        )),
        on(A::Reactivate, S::Suspended, S::Active),
        on(A::Close, [S::Active, S::Suspended], S::Closed),
    )
    ->build();
```

`POST /v1/users/{id}/suspend` (or `reactivate`, `close`) with `If-Match` runs it. A move the status
doesn't allow is a 409 (`A closed user can't reactivate.`); a refused guard is a 422 with its code and
reason. The machine writes through an `AtomicCallbackStore` whose compare-and-set is the same versioned
`UPDATE` as `PATCH`, so a concurrent change makes it lose (412) instead of overwriting.

The definition holds no state, so it is built once per worker. Each request runs a machine of its own.
`UserLifecycle::definition()->toMermaid()` draws it.
