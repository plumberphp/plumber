---
description: "Take a webhook's work off the request path: answer 202, queue the payload, and run idempotent stages in queue workers over RabbitMQ."
---

# Background jobs

Answer the request and queue the work. A marketplace calls the order webhook again when it gets no answer in time,
so the handler only queues the raw payload and answers 202:

<<< @/examples/app/src/Http/Controller/OrderController.php#webhook{php}

<<< @/examples/app/src/Order/Intake/QueuedOrderIntake.php#accept{php}

A queue worker runs each stage. Intake normalizes the order, stores it once and queues acceptance:

<<< @/examples/app/src/Order/Job/IntakeOrder.php#intake{php}

Acceptance does the marketplace-independent part, then announces `OrderAccepted` to the warehouse, invoicing and the
rest:

<<< @/examples/app/src/Order/Job/AcceptOrder.php#accept{php}

`RabbitMq` binds `Jobs` and `Worker`, and connects on first use. Without `RABBITMQ_URL`, `InlineOrderIntake` runs
both stages in the request, so the example needs no broker:

<<< @/examples/app/bootstrap.php#queues{php}

- Only orders their marketplace signed get in: `VerifyOrderSignature` checks an HMAC of the raw body with that
  marketplace's secret, so nobody else can place an order or take an order id first. `GET /orders/…` needs an API key.
- The signature covers the body alone, as WooCommerce's does, so a copy of a signed order can be sent again. Its order
  id turns the copy away: for 30 days in Redis, for every worker; in memory, only in the worker that took the order.
- Delivery is at least once: a job can run twice, so every stage is idempotent.
- One queue worker per queue (`php bin/queue-worker.php orders.intake`, then `orders.accept`): the stages scale and
  fail apart. A job that keeps failing is parked in `<queue>.failed`, and the jobs behind it go on.
- [RabbitMQ](/rabbitmq/) covers retries and delays; [Redis](/redis/) has a queue too.

Full code: [`examples/app/src/Order`](https://github.com/plumberphp/plumber/tree/main/examples/app/src/Order),
[`bin/queue-worker.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/bin/queue-worker.php).
