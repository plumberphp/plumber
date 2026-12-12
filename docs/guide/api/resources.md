---
description: "A JSON:API resource and cursor pagination: the whole chain from route to response."
---

# Resources and pagination

The resource and the paging that every list endpoint shares. This page is part of [API patterns](/guide/api-patterns), which has the pipeline and how to run the example app.

[[toc]]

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
