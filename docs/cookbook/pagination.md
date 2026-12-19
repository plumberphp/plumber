---
description: "Cursor pagination as JSON:API: one row more than the page to find the next one, and first, prev and next links built from the route."
---

# Pagination

Page by cursor, not by offset. The cursor is the id next to the page, so rows added meanwhile don't shift the pages,
and each read is an index range. The handler parses the query, runs the use case and adds the links:

<<< @/examples/app/src/Http/Controller/UserResourceController.php#index{php}

`ListUsers` reads one row more than the page: that row says whether another page follows, without a `COUNT(*)`.

<<< @/examples/app/src/User/UseCase/ListUsers.php#page{php}

`CursorLinks` builds the links with `$router->url()`, `null` past either end. It knows routes, not users, so every
list can share it:

<<< @/examples/app/src/JsonApi/CursorLinks.php#links{php}

- `GET /v1/users?page[size]=2&page[after]=4` follows the JSON:API
  [cursor pagination profile](https://jsonapi.org/profiles/ethanresnick/cursor-pagination/). `page[before]` reads
  backwards: `ORDER BY id DESC`, then reversed.
- `PageQuery` answers a bad `page[size]` (1 to 100), or `page[after]` with `page[before]`, with a 400 that names the
  parameter.

Full code: [`ListUsers.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/UseCase/ListUsers.php),
[`PageQuery.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/JsonApi/PageQuery.php),
[`CursorLinks.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/JsonApi/CursorLinks.php),
[`PdoUserRepository.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Repository/PdoUserRepository.php).
