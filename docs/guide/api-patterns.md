---
description: "The example app's /v1 API: how its pipeline is wired and how to run it, with pages on the JSON:API resource and pagination, validation and limits, and extensions, webhooks and lifecycle."
---

# API patterns

The [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) serves its users a second
time under `/v1`, as a [JSON:API](https://jsonapi.org/format/1.1/) resource, with the patterns a public API
grows: field errors that point into the document, cursor pagination, ETags, an idempotent POST, rate limits,
signed webhooks and a lifecycle with rules. Every piece is a plain class in `examples/app/src` with tests in
`examples/app/tests`. Copy what you need; none of it is a package.

```php
$app->extend(
    new Tracing(),
    new Health(['database' => DatabaseCheck::class]),
    new ApiAuth(ApiKeys::parse((string) getenv('API_KEYS'))),
    new Idempotency(),
    new RateLimiting(limit: 120, window: 60),
);

$app->group('/v1', static function (Router $routes): void {
    $routes->controllers(UserResourceController::class);
}, middleware: [
    JsonApiMiddleware::class,                // errors as JSON:API (or problem+json)
    Throttle::class,                         // per client address, so rejected keys count too
    Authenticate::class,                     // Bearer API key → Principal
    Throttle::class,                         // per key, 429 past the limit
    new RequireScope(read: 'users:read', write: 'users:write'),
    Idempotent::class,                       // Idempotency-Key on POST/PATCH
]);
```

The order matters: `JsonApiMiddleware` is outermost so it renders every error below it; `Throttle` runs
twice: in front of `Authenticate` it counts per client address, so requests with a wrong key are limited too, and behind
it per API key. `Idempotent` sits behind `Authenticate`, so it stores per API key.

<ArchifyDiagram name="api-pipeline" title="The /v1 middleware chain: guards in order, each with its own early answer" :height="420" />

## Run it

```bash
cd examples/app
docker compose up -d
curl -H 'Authorization: Bearer change-me' localhost:8080/v1/users
```

`API_KEY` becomes one key with every scope. `API_KEYS` lists several, `name:key:scope scope;…`, so a
read-only key is `dashboard:s3cret:users:read`. `RATE_LIMIT` is requests per minute per key or address (120).

MariaDB runs `examples/app/database/*.sql` only on a fresh volume. A database created before this page
needs `003_users_version.sql`, `004_api_patterns.sql` and `005_users_status.sql` applied by hand, or
`docker compose down -v` to start over.

## Read on

- [Resources and pagination](/guide/api/resources): a JSON:API resource and cursor pagination, from route to response.
- [Validation, concurrency and limits](/guide/api/safety): Respect\Validation behind a Result, ETag and If-Match, Idempotency-Key, rate limits.
- [Extensions, webhooks and lifecycle](/guide/api/integration): health, tracing and API keys, signed webhooks, a state machine.
