---
description: "The example app's /v1 API: a JSON:API resource with cursor pagination, Respect\\Validation behind a Result, health, tracing and API-key extensions, Idempotency-Key, rate limits, signed webhooks and a state-machine lifecycle."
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
    Authenticate::class,                     // Bearer API key → Principal
    Throttle::class,                         // per key, 429 past the limit
    new RequireScope(read: 'users:read', write: 'users:write'),
    Idempotent::class,                       // Idempotency-Key on POST/PATCH
]);
```

The order matters: `JsonApiMiddleware` is outermost so it renders every error below it; `Throttle` and
`Idempotent` sit behind `Authenticate`, so they count and store per API key, not per address.

## Run it

```bash
cd examples/app
docker compose up -d
curl -H 'Authorization: Bearer change-me' localhost:8080/v1/users
```

`API_KEY` becomes one key with every scope. `API_KEYS` lists several, `name:key:scope scope;…`, so a
read-only key is `dashboard:s3cret:users:read`. `RATE_LIMIT` is requests per minute per key (120).

MariaDB runs `examples/app/database/*.sql` only on a fresh volume. A database created before this page
needs `003_users_version.sql`, `004_api_patterns.sql` and `005_users_status.sql` applied by hand, or
`docker compose down -v` to start over.

## A JSON:API resource

`JsonApiResponder` writes the documents (`application/vnd.api+json`, `{"jsonapi": {"version": "1.1"}}`);
`JsonApiMiddleware` answers 415 to a body of another media type and turns every `ApiProblem` (and every
`HttpException`, a routing 404 included) into error objects:

```json
{"errors": [{"status": "422", "title": "Invalid input",
  "detail": "Email must be an email address", "source": {"pointer": "/data/attributes/email"}}]}
```

A client that sends `Accept: application/problem+json` gets the same failure as
[RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem details instead. The controller throws one
`ApiProblem`; the format is the middleware's choice.

The spec gives some failures their own status, and `UserResourceController` follows it: 409 for a `type`
that isn't `users` or an id that isn't the URL's, 403 for a client-generated id on a POST (this server
makes the ids), 201 with `Location` for a created user.

## Cursor pagination

`GET /v1/users?page[size]=2&page[after]=4` follows the JSON:API
[cursor pagination profile](https://jsonapi.org/profiles/ethanresnick/cursor-pagination/). The cursor is
the last id the client saw, so the page doesn't shift when rows are added, and the query is an index
range instead of an `OFFSET` scan:

```php
$users = $this->users->page($after, $query->size + 1);   // one more than the page
$hasNext = count($users) > $query->size;
```

The extra row says whether there is a next page, without a `COUNT(*)`. `page[before]` reads backwards
(`ORDER BY id DESC`, then reversed). The `links` hold `first`, `prev` and `next`, built by
`CursorLinks` with `$router->url()`, and `null` past either end. `PageQuery` answers a bad
`page[size]`, or `after` and `before` together, with a 400 naming the parameter:
`"source": {"parameter": "page[size]"}`.

### The whole chain

Six pieces, each with one job; the cursor never leaves the first two as anything but an `int`.

**Database.** The primary key is the index, so both directions are a range scan. No extra index, no `COUNT(*)`:

```sql
CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
```

**Model.** A readonly entity; `id` is the cursor:

```php
final readonly class User
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public DateTimeImmutable $createdAt,
    ) {}
}
```

**Repository.** Two reads, both ordered by `id` and both asked for a limit; the repository doesn't know what a page is.
`pageBefore()` reads `DESC` to land next to the cursor, then flips the rows back:

```php
interface UserRepositoryInterface
{
    /** @return list<User> up to $limit users with id > $afterId, ascending */
    public function page(int $afterId, int $limit): array;

    /** @return list<User> up to $limit users with id < $beforeId, ascending */
    public function pageBefore(int $beforeId, int $limit): array;
}

final readonly class PdoUserRepository implements UserRepositoryInterface
{
    public function __construct(private DatabaseInterface $db) {}

    #[\Override]
    public function page(int $afterId, int $limit): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  name,
                  email,
                  created_at
                FROM
                  users
                WHERE 1=1
                  AND id > :after
                ORDER BY
                  id
                LIMIT
                  :limit
                SQL,
            ['after' => $afterId, 'limit' => $limit],
        ));
    }

    #[\Override]
    public function pageBefore(int $beforeId, int $limit): array
    {
        return array_reverse(array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  name,
                  email,
                  created_at
                FROM
                  users
                WHERE 1=1
                  AND id < :before
                ORDER BY
                  id DESC
                LIMIT
                  :limit
                SQL,
            ['before' => $beforeId, 'limit' => $limit],
        )));
    }

    private static function hydrate(Row $row): User
    {
        return new User(
            $row->int('id'),
            $row->string('name'),
            $row->string('email'),
            new DateTimeImmutable($row->string('created_at')),
        );
    }
}
```

**Page.** What the service hands back: the rows and the cursor of each adjacent page, `null` where there is none.
Generic, so any list can reuse it:

```php
/** @template-covariant T */
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public ?int $prevCursor,
        public ?int $nextCursor,
    ) {}
}
```

**Service.** `ListUsers` owns the cursor rules. It asks for `size + 1`, trims the extra row, and works out which
adjacent pages exist: one row more than the page shows whether another lies further in the direction of travel; the
other direction has one whenever the client arrived through a cursor. The cursors are the first and last id on the
page:

```php
final readonly class ListUsers
{
    public function __construct(private UserRepositoryInterface $users) {}

    /** @return Page<User> */
    public function __invoke(PageQuery $query): Page
    {
        if ($query->before !== null) {
            $users = $this->users->pageBefore($query->before, $query->size + 1);
            $more = count($users) > $query->size;

            // Read backwards the surplus row is the farthest one: the first.
            return self::page($more ? array_slice($users, offset: 1) : $users, hasPrev: $more, hasNext: true);
        }

        $after = $query->after ?? 0;
        $users = $this->users->page($after, $query->size + 1);

        return self::page(
            array_slice($users, offset: 0, length: $query->size),
            hasPrev: $after > 0,
            hasNext: count($users) > $query->size,
        );
    }

    /** @param list<User> $users */
    private static function page(array $users, bool $hasPrev, bool $hasNext): Page
    {
        return new Page(
            $users,
            $hasPrev && $users !== [] ? $users[0]->id : null,
            $hasNext && $users !== [] ? $users[array_key_last($users)]->id : null,
        );
    }
}
```

**Links.** `CursorLinks` turns a `Page` into the JSON:API `links` object. It knows routes and query parameters,
not users, so every paginated collection shares it:

```php
final readonly class CursorLinks
{
    public function __construct(private Router $router) {}

    /** @param Page<mixed> $page */
    public function for(string $route, ServerRequestInterface $request, PageQuery $query, Page $page): array
    {
        $size = ['page[size]' => $query->size];

        return [
            'self' => (string) $request->getUri(),
            'first' => $this->router->url($route, $size),
            'prev' => $page->prevCursor === null
                ? null
                : $this->router->url($route, [...$size, 'page[before]' => $page->prevCursor]),
            'next' => $page->nextCursor === null
                ? null
                : $this->router->url($route, [...$size, 'page[after]' => $page->nextCursor]),
        ];
    }
}
```

**Controller.** Left with HTTP only: parse the query (`PageQuery`, a 400 on a bad one), call the use case, shape
the document. Controller methods take their collaborators as parameters, so the container injects them:

```php
#[Route(Method::Get, '/users', name: 'v1.users.index')]
public function index(
    ServerRequestInterface $request,
    ListUsers $list,
    CursorLinks $links,
): ResponseInterface {
    $query = PageQuery::fromQuery($request->getQueryParams());
    $page = $list($query);

    return $this->responder->collection(
        array_map($this->presenter->resource(...), $page->items),
        $links->for('v1.users.index', $request, $query, $page),
        ['page' => ['size' => $query->size]],
    );
}
```

### One rule for every endpoint

The controller never holds a repository: each endpoint calls one use case (`ListUsers`, `GetUser`, `RegisterUser`,
`UpdateUser`; the lifecycle's `UserLifecycle` is one too) and gets a `Result` back. Two small classes keep the
rest out of the controller:

- `UserPresenter` shapes a `User` as the JSON:API resource object and as its ETag.
- `UserProblems` is the one place the domain's errors (`UserNotFound`, `VersionMismatch`, `EmailTaken`,
  `TransitionRefused`, `InvalidInput`) become HTTP answers, so a use case's `Result` ends in
  `->unwrapOrElse(UserProblems::raise(...))`.

```php
$user = $get($id)->unwrapOrElse(UserProblems::raise(...));          // GET /v1/users/{id}
$user = $update($current, $changes)->unwrapOrElse(UserProblems::raise(...));   // PATCH
```

Use cases know neither HTTP nor a concrete repository: they take `UserRepositoryInterface`, so a test can swap
`InMemoryUserRepository` in at the bottom. Pest architecture tests (`tests/Unit/ArchitectureTest.php`) keep the
layers apart: the controller can't use a repository or `Plumber\Database`, and use cases and entities can't use
anything HTTP. None of the layers holds per-request state, so all of them are safe in a FrankenPHP worker.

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
| the first request still running | 409 with `Retry-After` |
| the key used with another body | 422 |
| the first request failed (threw or 5xx) | runs again: a failure frees the key |

Keys are per API key and expire after a day. Without the header, requests pass through unchanged.

## Rate limits

`Throttle` counts requests per API key in fixed windows, one row per key in `rate_limits`:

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
  otherwise), compared with `hash_equals()`, over the raw body as it arrived.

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
