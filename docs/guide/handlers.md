---
description: "How Plumber fills a handler's arguments, what a handler may return and how that becomes a response, and Responder."
---

# Handlers

A handler is the code a [route](/guide/routing) runs: a closure, a controller method or an invokable class.
Plumber fills in its arguments by each parameter's name and type, and turns what it returns into an HTTP
response. You never build the argument list yourself.

## Arguments

Each parameter is resolved in this order:

1. **The request**, for a parameter typed `ServerRequestInterface`.
2. **A route parameter of the same name**, cast to the declared type:
   - `string` as is;
   - `int`, `float` and `bool` from canonical spellings only (`42`, `-7`, `1.5`, `true`, `0`): `042`, `+42`,
     `1e3` and `yes` don't fit;
   - a backed enum through `tryFrom()`;
   - a union takes the narrowest member the value fits.

   A value that doesn't fit is a **404**: there is no such resource.
3. **A service from the container**, for a class or interface type.
4. **The default value**; for a class type without one, an instance the container builds; then `null` for a
   nullable type.

The order of the parameters doesn't matter, only their names and types. A parameter nothing can fill is a
configuration error: the handler throws, the client gets a 500 and the log says what to fix.

```php
enum Format: string { case Iso = 'iso'; case Unix = 'unix'; }

$app->get('/time/{format}', static fn(Format $format, Clock $clock): array => [
    'now' => $format === Format::Unix ? $clock->now()->getTimestamp() : $clock->now()->format(DATE_ATOM),
]);
// GET /time/unix → {"now":1767323045}    GET /time/nope → 404
```

`$format` comes from the path and `$clock` from the container. To hand out an interface, bind it first
([Container](/guide/container#binding)).

## Controllers

A controller gets constructor injection, and each method gets the per-call injection above. This one needs a
repository, which you bind in `bootstrap.php`:

```php
interface NoteRepository
{
    public function find(int $id): ?array;
}
```

```php
final readonly class NoteController
{
    public function __construct(private NoteRepository $notes) {}

    #[Route(Method::Get, '/notes/{id:\d+}', name: 'notes.show')]
    public function show(int $id): array
    {
        return $this->notes->find($id) ?? throw new HttpException(Status::NotFound, "Note {$id} not found.");
    }
}
```

The [example app's `UserController`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/UserController.php)
does the same with `Result` values: it maps each expected failure to a status and throws `HttpException` for the
rest. Reading a JSON body needs [`JsonBodyParser`](/guide/middleware#jsonbodyparser).

<ArchifyDiagram name="result-flow" title="From a Result to an HTTP answer: POST /users" :height="640" />

## Return values

| Return | Response |
|---|---|
| a `ResponseInterface` | sent as is |
| an array or `JsonSerializable` | `200` JSON |
| a string or `Stringable` | `200` `text/plain; charset=utf-8` |
| `null` | `204 No Content` |

Anything else is a defect: it throws, and the client gets a 500. That includes an `int`, a `bool` and, on
purpose, a `Result`. A `Result` is `JsonSerializable`, so returning one would answer `200` with its envelope,
an error's payload included. Map it with `->match(ok: …, err: …)` first. A `Row` can't be returned either: map
it to an array that says what the client sees.

## Responder

A plain value is a `200`. Take `Responder` when you need another status or headers:

```php
$app->post('/jobs', static fn(Responder $respond): Response => $respond->json(['id' => 7], Status::Accepted, [
    'location' => '/jobs/7',
]));
// also: text('created', Status::Created), noContent(),
//       redirect('/login', Status::SeeOther)
```

A status is a `Plumber\Http\Enum\Status` case or the code itself: `Status::Accepted` and `202` answer the same.
JSON is encoded with unescaped slashes and Unicode, zero fractions kept (`1.0` stays `1.0`), and invalid UTF-8
replaced with U+FFFD instead of failing the response. Data that can't be encoded at all (`INF`, a recursive
structure) throws `JsonException`, a 500.

For an error answer, throw `HttpException`: see [Error handling](/guide/error-handling). Keep per-request data
in locals and arguments: [Worker mode](/guide/worker-mode) says why.
