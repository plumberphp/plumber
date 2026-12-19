---
description: "Recipes for common API problems, each solved by tested code from the example app: input, auth, caching, uploads, retries, pagination, webhooks, jobs, schema, locks, encryption and streaming."
---

# Cookbook

One problem per recipe, solution first, with code from the
[example app](https://github.com/plumberphp/plumber/tree/main/examples/app) and its siblings, whose tests run it.

- [Validate input](/cookbook/validate-input): a typed value, or a 422.
- [Auth and CORS](/cookbook/auth-and-cors): API keys, scopes and browser origins.
- [HTTP caching](/cookbook/http-caching): ETags, 304s and safe updates.
- [Uploads](/cookbook/uploads): store an image safely.
- [Idempotency and rate limits](/cookbook/idempotency-and-rate-limits): retries run once; callers slow down.
- [Pagination](/cookbook/pagination): cursor pages with links.
- [Webhooks](/cookbook/webhooks): sign, send and verify.
- [State transitions](/cookbook/state-transitions): a status that follows rules.
- [Health checks](/cookbook/health-checks): liveness and readiness.
- [SSE and WebSockets](/cookbook/realtime): push data to browsers.
- [Background jobs](/cookbook/background-jobs): slow work off the request.
- [Schema and migrations](/cookbook/schema-and-migrations): create tables, then change them.
- [Reserve stock](/cookbook/reserve-stock): two buyers, one unit left.
- [Encrypt personal data](/cookbook/encrypt-personal-data): a dump that reveals nothing.
- [Stream a large feed](/cookbook/stream-a-large-feed): a million rows in flat memory.

Imported code leaves out its `use` lines; these names recur:

```php
use Plumber\Database\Contract\DatabaseInterface as Database;
use Plumber\Http\{Enum\Method, Exception\HttpException, Responder};
use Plumber\Result\Result;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\RequestHandlerInterface as Handler;

use function Plumber\Result\{err, ok};
```

Run the example app: `cd examples/app && docker compose up --build` (API key `change-me`). Its main files:

<ProjectTree />
