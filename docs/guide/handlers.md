---
description: "How handler arguments are resolved, what return values become, Responder, and HttpException."
---

# Handlers and responses

## Arguments

`HandlerInvoker` resolves each handler parameter, in this order:

1. **The request**, for a parameter typed `ServerRequestInterface` (or the concrete class).
2. **A route parameter of the same name**, cast to the declared type:
   - `string` as is;
   - `int`, `float`, `bool` from **canonical spellings only**: `42`, `-7`, `1.5`, `true`/`false`/`1`/`0`.
     `042`, `+42`, ` 42`, `-0` and `yes` don't fit;
   - a backed enum through `tryFrom()`;
   - a union type takes the narrowest member the value fits: `int`, `float`, `bool`, a backed enum,
     then `string` (PHP reorders a union's members, so their written order can't decide).

   A value that doesn't fit is a **404**: there is no such resource.
3. **A service from the container**, for a class or interface type.
4. **The default value**, then **null** for a nullable type.

Anything else is a configuration error and throws.

```php
enum TimeFormat: string { case Iso = 'iso'; case Unix = 'unix'; }

$app->get('/time/{format}', static fn(TimeFormat $format, ClockInterface $clock): array => [
    'now' => $format === TimeFormat::Unix ? $clock->now()->getTimestamp() : $clock->now()->format(DATE_ATOM),
]);
// GET /time/unix → 200, GET /time/nope → 404
```

Controllers get constructor injection; methods get the per-call injection above:

```php
#[Route(Method::Post, '/users', name: 'users.store')]
public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
{
    return $register((array) $request->getParsedBody())->match(
        ok: fn(User $user) => $this->respond->json($user, 201, ['location' => $this->router->url('users.show', ['id' => $user->id])]),
        err: fn(InvalidInput|EmailTaken $error) => match (true) {
            $error instanceof InvalidInput => $this->respond->json(['errors' => $error->errors], 422),
            default => $this->respond->json(['error' => 'Already registered.'], 409),
        },
    );
}
```

::: warning Decoded parameters
Values arrive percent-decoded, so `%2e%2e` becomes `..`, and any parameter, not only a catch-all, can
contain `/`, `..` and NUL. Constrain them (`{id:[A-Za-z0-9_-]+}`), or validate them (`realpath()` plus a
base-directory check) before they touch the filesystem.
:::

## Return values

| Return | Response |
|---|---|
| a `ResponseInterface` | sent as is |
| an array or `JsonSerializable` | `200` JSON |
| a string or `Stringable` | `200` `text/plain; charset=utf-8` |
| `null` | `204 No Content` |

Anything else is a defect and throws.

## Responder

Inject `Responder` when you need a status or headers:

```php
$respond->json($data, 201, ['location' => '/users/7']);
$respond->text('pong');
$respond->noContent();
$respond->redirect('/login', 303);
```

JSON is encoded with unescaped slashes and Unicode, zero fractions preserved, and invalid UTF-8
replaced with U+FFFD instead of failing the response.

## HTTP errors

Throw `HttpException` for an HTTP answer from anywhere in the pipeline:

```php
throw new HttpException(404, "User {$id} not found.");
throw new HttpException(401, headers: ['www-authenticate' => 'Bearer']);
```

The response is `{"error": "<message>"}` with that status and headers. Without a message, the standard
reason phrase is used. See [failure handling](/reference/security#failure-handling) for everything else.
