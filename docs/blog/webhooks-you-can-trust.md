---
title: Webhooks you can trust
description: "An unsigned webhook endpoint runs whatever anyone posts to it. Sign the raw bytes, bound the timestamp and remember each id, as Standard Webhooks does."
publishedAt: 2026-12-20
tags: [security, webhooks]
coverAlt: "A blue pipe runs through a valve with a copper seal and a clock gauge; a branch below it drains a red drop away."
---

A webhook endpoint is a URL that does work when something POSTs to it: mark an order paid, provision an account,
send an email. If the endpoint checks nothing, "something" is anyone who learns the URL. And even when every call is
genuine, the sender will deliver some of them twice.

This post walks through what goes wrong with an open endpoint and how the webhooks example in the
[cookbook](/cookbook/webhooks) closes each gap, in the [Standard Webhooks](https://www.standardwebhooks.com/) format
so the other side can use any library that speaks it.

## Five ways an open endpoint goes wrong

**Forged calls.** URLs leak: into logs, browser history, a screenshot in a ticket. A request body that says
`{"type": "invoice.paid"}` proves nothing about who sent it.

**Replays.** Signing fixes forgery, but a signed message captured once (from a proxy log, a misconfigured
debug tool) is still a valid signed message tomorrow. Sending it again marks the invoice paid again.

**Redelivery.** The sender can't tell "the receiver handled it but the answer was lost" from "the receiver never
got it", so it retries. A Standard Webhooks sender keeps retrying for days. Without a memory, the receiver does the
work twice.

**Timing leaks.** Comparing the expected signature with `===` stops at the first byte that differs. Measured over
many requests, the time it takes tells an attacker how many leading bytes of a guess are right, and the signature
can be found byte by byte.

**Signing the wrong bytes.** The sender signs the bytes it sent. A receiver that verifies
`json_encode(json_decode($body))` instead checks a different string: whitespace, key order and number formats all
change on the round trip. Valid messages fail, and the tempting "fix" is to switch the check off.

## The message: three headers and the body

Standard Webhooks puts everything the receiver needs in three headers:

```http
POST /webhooks/inbound HTTP/1.1
Content-Type: application/json
webhook-id: msg_2a9f0c41d7b6e83e5a1f9c02
webhook-timestamp: 1800000000
webhook-signature: v1,4ev38ERqqx31cx21BjMDkqe5nJGA1fAnnec16F4mcEk=

{"type":"user.registered","timestamp":"2027-01-15T08:00:00+00:00","data":{"id":1}}
```

The signature is an HMAC-SHA256, keyed with a shared secret, over `{webhook-id}.{webhook-timestamp}.{body}`, encoded
as base64 behind a `v1,` version tag. The id and the timestamp are inside the signed string, so neither can be
swapped without breaking it. The secret is `whsec_` followed by base64 of random bytes; the example refuses anything
shorter than 24 bytes. Generate one with `openssl rand -base64 32`.

`WebhookSecret` signs and verifies. A test pins `sign()` to the output of the Standard Webhooks reference
implementation:

<<< @/examples/app/src/Extension/Webhooks/ValueObject/WebhookSecret.php#signature{php}

Read `verify()` in order. Missing headers fail first. Then the timestamp must lie within `$tolerance` seconds of now,
300 by default. Then each signature in the header is compared with `hash_equals()`, which takes the same time
whether the first byte differs or the last. The header can carry several signatures separated by spaces: while you
rotate a secret, the sender signs with both, and the receiver accepts either.

## Sending

`WebhookSender` builds the body once, signs exactly those bytes, and hands both to the transport:

<<< @/examples/app/src/Extension/Webhooks/WebhookSender.php#send{php}

The id is `msg_` and 12 random bytes in hex. The receiver uses it to recognise a retry, so a retry must keep it.

In the example app, a listener sends `user.registered` inside the request that registers the user. `CurlTransport`
allows the receiver two seconds for the whole exchange and stops reading at the status line, so a slow receiver
can't hold the request hostage. A failed delivery is logged, and the user is registered either way. A webhook that
must arrive belongs in an outbox table that a queue worker sends and retries.

## Verifying the bytes that were signed

The receiving side is a PSR-15 middleware, `VerifyWebhook`, on `POST /webhooks/inbound`. It verifies
`(string) $request->getBody()`, the raw request body, never a parsed one. The difference is easy to show with the
test vector's body, which has a space after the colon:

```php
$raw = '{"test": 2432232314}';                  // the bytes that were signed
$signature = $secret->sign('msg_1', 1_000, $raw);
$parsed = json_decode($raw, associative: true);  // what a framework hands you

$secret->verify('msg_1', '1000', $signature, $raw, now: 1_000)
    ->isOk();                                    // true
$secret->verify('msg_1', '1000', $signature, json_encode($parsed), now: 1_000)
    ->isOk();                                    // false: {"test":2432232314}
```

One byte is gone, and the HMAC is a different number.

The whole middleware is four checks in a row, each one a valve that closes the pipe before the next:

<BlogImage id="webhooks-you-can-trust/valves" alt="A pipe from the sender passes four valves: headers present, timestamp within five minutes, signature matches, id not seen. The first three drain to 400 Bad Request, the fourth to 204 No Content, and only what passes all four reaches the handler." caption="VerifyWebhook: three checks answer 400, a seen id answers 204, and only a new, signed, recent message reaches the handler." />

<<< @/examples/app/src/Extension/Webhooks/Middleware/VerifyWebhook.php#verify{php}

## Five minutes, then the id

The timestamp window closes the door on old captures: a message signed more than five minutes ago gets a 400, so a
log leaked next week is worthless. Five minutes is still enough for a replay, though, and it does nothing about
redelivery: a sender's retry carries a fresh timestamp and a fresh signature over the same id.

So the middleware also remembers every id it lets through, in a `SeenSetInterface`, for four days
(`KEEP_SECONDS = 345_600`). The spec's example retry schedule makes its last attempt just over three days after
the first, so four days covers it. A seen id is answered with 204 No Content, a success: the sender stops retrying,
and the handler doesn't run.

<BlogImage id="webhooks-you-can-trust/arrivals" alt="A timeline of one message, msg_1, arriving four times: at 0 seconds it is handled; at 30 seconds the sender's re-signed retry gets 204; at 125 seconds a replay of the original gets 204; after 300 seconds the replay is refused with 400." caption="One message, four arrivals. The id catches the retry and the replay inside the window; the timestamp catches everything after it." />

The test suite plays exactly this: the original, a replay, the sender's retry re-signed 30 seconds later, the
original again, a second message, and the original once more at 125 seconds. Six requests get 204, and the log
shows `msg_1` handled once and `msg_2` once.

Two details make the memory safe:

- **Failure frees the id.** If the handler throws or answers 5xx, the middleware calls `forget()`, so the sender's
  next retry is handled instead of acknowledged. Remembering a message you failed to process would lose it.
- **The store is the lock.** `PdoSeenSet` inserts the id (its SHA-256, so any id fits a `CHAR(64)` key) into a table
  whose primary key is the duplicate check; `RedisSeenSet` uses `SET NX` with an expiry. Of two deliveries racing
  each other on different workers, exactly one insert wins. `InMemorySeenSet` is there for tests.

## What you get

A receiver built this way answers 400 to anything it didn't sign or signed too long ago, handles each message once,
and leaks nothing through its comparison. A sender built this way produces messages any Standard Webhooks library
verifies, and a Standard Webhooks sender's messages pass this receiver.

None of it is framework magic: a value object, a middleware and a set with a primary key. The parts that matter are
the order of the checks and the bytes they run on.

- The recipe: [Webhooks](/cookbook/webhooks), with the diagram of both directions.
- Related: [Idempotency keys](/cookbook/idempotency-and-rate-limits) for the same "once" guarantee on your own API, and the
  [security reference](/reference/security).
- The code:
  [`examples/app/src/Extension/Webhooks/`](https://github.com/plumberphp/plumber/tree/main/examples/app/src/Extension/Webhooks)
  and its tests in
  [`ApiPatternsTest.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Feature/ApiPatternsTest.php).
