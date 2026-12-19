---
description: "Sign the webhooks you send and verify the ones you receive in the Standard Webhooks format, and handle a redelivered message once."
---

# Webhooks

Sign with one shared secret in the [Standard Webhooks](https://www.standardwebhooks.com/) format: an HMAC-SHA256 over
`{webhook-id}.{webhook-timestamp}.{body}`, sent as `webhook-signature: v1,<base64>`. Any receiver with a Standard
Webhooks library can check it.

<<< @/examples/app/src/Extension/Webhooks/ValueObject/WebhookSecret.php#signature{php}

Sending adds the three headers to a JSON body:

<<< @/examples/app/src/Extension/Webhooks/WebhookSender.php#send{php}

Receiving, `VerifyWebhook` guards the inbound route. It checks the raw body, the bytes that were signed, and
acknowledges a message it has passed before with a 204, so a redelivery does the work once:

<<< @/examples/app/src/Extension/Webhooks/Middleware/VerifyWebhook.php#verify{php}

<ArchifyDiagram name="webhooks" title="Signed webhooks, out and in" :height="520" />

- The timestamp must lie within five minutes of now, so a captured message can't be replayed later.
- `SendUserWebhook`, a listener, sends `user.registered` inside the request and logs a failed delivery. A webhook
  that must arrive belongs in an outbox table that a queue worker sends and retries.
- The secret is `whsec_` and base64 of random bytes: `WEBHOOK_SECRET=whsec_$(openssl rand -base64 32)`.

Full code: [`Webhooks/`](https://github.com/plumberphp/plumber/tree/main/examples/app/src/Extension/Webhooks),
[`SendUserWebhook.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Listener/SendUserWebhook.php).
