---
description: "A liveness endpoint that only says the process answers, and a readiness endpoint that runs a check per dependency and answers 503 when one fails."
---

# Health checks

Serve two probes. `GET /health/live` answers 200 while the process can answer at all: restart it when that fails.
`GET /health/ready` runs a check per dependency and answers 503 when one fails: send it no traffic until it passes.
The `Health` extension registers both:

<<< @/examples/app/bootstrap.php#extensions{php}

A check returns a `Result`: a database that doesn't answer is an expected failure, not a defect.

<<< @/examples/app/src/Extension/Health/Check/DatabaseCheck.php#check{php}

The readiness route runs every check and times it:

<<< @/examples/app/src/Extension/Health/Health.php#ready{php}

- The body is `application/health+json`, sent with `Cache-Control: no-store`, so a probe always sees the state now.
- In a worker, a lost connection is dropped and the next probe connects anew.

Full code: [`Health.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Health/Health.php),
[`DatabaseCheck.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/Health/Check/DatabaseCheck.php).
