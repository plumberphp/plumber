---
description: "How handler arguments are resolved, what return values become, Responder, HttpException, and what stays safe in worker mode."
---

# Handlers and responses

A handler is the code a [route](/guide/routing) runs: a closure, a controller method or an invokable class.
Plumber fills in its arguments by looking at each parameter's name and type, and turns what it returns into
an HTTP response. You never build the argument list yourself.

## Arguments

`HandlerInvoker` resolves each handler parameter, in this order:

1. **The request**, for a parameter typed `ServerRequestInterface` (or the concrete class).
2. **A route parameter of the same name**, cast to the declared type:
   - `string` as is;
   - `int`, `float`, `bool` from **canonical spellings only**: `42`, `-7`, `1.5`, `true`/`false`/`1`/`0`.
     `042`, `+42`, ` 42`, `1e3` and `yes` don't fit;
   - a backed enum through `tryFrom()`;
   - a union type takes the narrowest member the value fits: `int`, `float`, `bool`, a backed enum,
     then `string` (PHP reorders a union's members, so their written order can't decide).

   A value that doesn't fit is a **404**: there is no such resource.
3. **A service from the container**, for a class or interface type.
4. **The default value**, then **null** for a nullable type.

The order of the parameters in the signature doesn't matter, only their names and types.

A parameter that none of these can fill is a configuration error: the handler throws, the client gets a 500
and the log says what to fix.

```php
$app->get('/hello/{name}', static fn(string $nam): string => "Hello, {$nam}");
// GET /hello/Ada → 500. Logged: Parameter $nam of {closure:…}() cannot be resolved. Name it after a route
// parameter ({nam} in the path), bind its class in the container, or give it a default value.
```

### A route parameter, cast

```php
enum TimeFormat: string { case Iso = 'iso'; case Unix = 'unix'; }

final readonly class Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}

$app->get('/time/{format}', static fn(TimeFormat $format, Clock $clock): array => [
    'now' => $format === TimeFormat::Unix ? $clock->now()->getTimestamp() : $clock->now()->format(DATE_ATOM),
]);
// GET /time/unix → 200, e.g. {"now":1767323045}
// GET /time/iso  → 200, e.g. {"now":"2026-01-02T03:04:05+00:00"}
// GET /time/nope → 404
```

`$format` comes from the path. `$clock` comes from the container, which builds `Clock` itself; to hand out an
interface, bind it first ([container](/guide/container#registering)). An int works like the enum: with
`int $id`, `GET /users/042` is a 404, and so is `GET /flags/yes` with `bool $flag`.

### A default value

```php
final readonly class Greet
{
    public function __invoke(string $name, string $greeting = 'Hello'): string
    {
        return "{$greeting}, {$name}!";
    }
}

$app->get('/greet/{name}', Greet::class);
// GET /greet/Ada → 200 "Hello, Ada!"
```

`$greeting` is in no path and has no class type, so it keeps its default.

### Controllers

A controller gets constructor injection, and its methods get the per-call injection above:

```php
use App\Shared\Error\InvalidInput;
use App\User\Contract\UserRepositoryInterface as UserRepository;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\{EmailTaken, UserNotFound};
use App\User\UseCase\RegisterUser;
use Plumber\Http\Enum\Method;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Routing\Attribute\Route;
use Plumber\Routing\Contract\RouterInterface;
use Psr\{Http\Message\ResponseInterface as Response, Http\Message\ServerRequestInterface as Request};

final readonly class UserController
{
    public function __construct(
        private UserRepository $users,
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): User
    {
        return $this->users->find($id)->unwrapOrElse(
            static fn(UserNotFound $e): never => throw new HttpException(404, "User {$e->id} not found."),
        );
    }

    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(Request $request, RegisterUser $register): Response
    {
        $input = $request->getParsedBody();

        return NewUser::fromInput(is_array($input) ? $input : [])
            ->andThen($register)
            ->match(
                ok: fn(User $user) => $this->respond->json($user, 201, [
                    'location' => $this->router->url('users.show', ['id' => $user->id]),
                ]),
                err: fn(InvalidInput|EmailTaken $error) => match (true) {
                    $error instanceof InvalidInput => $this->respond->json(['errors' => $error->errors], 422),
                    default => $this->respond->json(['error' => 'Already registered.'], 409),
                },
            );
    }
}
```

The `App\User\*` types are the app's own: the [example app](https://github.com/plumberphp/plumber/tree/main/examples/app)
has them. Expected failures (bad input, a taken e-mail, an unknown user) come back as `Result` values. The
controller maps each one to a status, or throws an `HttpException` ([HTTP errors](#http-errors)). Reading the
request body as JSON needs [`JsonBodyParser`](/guide/middleware#jsonbodyparser).

Follow one `POST /users` through those types: validation and the repository return a `Result`, only
`match()` turns it into a response, and anything unexpected throws to `ErrorMiddleware`.

<ArchifyDiagram name="result-flow" title="From a Result to an HTTP answer: POST /users" :height="640" />

::: warning Decoded parameters
Values arrive percent-decoded, so `%2e%2e` becomes `..`, and any parameter, not only a catch-all, can
contain `/`, `..` and NUL. Constrain them (`{id:[A-Za-z0-9_-]+}`), or validate them (`realpath()` plus a
base-directory check) before they touch the filesystem. See [routing](/guide/routing#path-syntax).
:::

## Return values

| Return | Response |
|---|---|
| a `ResponseInterface` | sent as is |
| an array or `JsonSerializable` | `200` JSON |
| a string or `Stringable` | `200` `text/plain; charset=utf-8` |
| `null` | `204 No Content` |

Anything else is a defect: it throws, and the client gets a 500. That includes an `int`, a `bool` and, on
purpose, a `Result`. A `Result` is `JsonSerializable`, so sending it would answer `200` with its envelope, an
error's payload included. Map it with `->match(ok: …, err: …)` first:

```php
use Plumber\Result\Result;

use function Plumber\Result\ok;

$app->get('/a', static fn(): array => ['id' => 7]);  // 200 {"id":7}
$app->get('/b', static fn(): string => 'pong');      // 200 pong
$app->get('/c', static fn(): null => null);          // 204
$app->get('/d', static fn(): int => 5);              // 500: an int is not a response
$app->get('/e', static fn(): Result => ok(5));       // 500: map the Result first
```

## Responder

Return a plain value for `200`. Inject `Responder` when you need another status or headers:

```php
$respond->json($data, 201, ['location' => '/users/7']); // 201, application/json, Location: /users/7
$respond->text('created', 201);                         // 201, text/plain; charset=utf-8
$respond->noContent();                                  // 204
$respond->redirect('/login', 303);                      // 303, Location: /login (302 by default)
```

```php
$app->post('/jobs', static fn(Responder $respond): Response => $respond->json(['id' => 7], 202));
```

JSON is encoded with unescaped slashes and Unicode, zero fractions preserved (`1.0` stays `1.0`), and
invalid UTF-8 replaced with U+FFFD instead of failing the response. Data that can't be encoded at all (`INF`,
`NAN`, a recursive structure) throws `JsonException`, a 500.

## HTTP errors

Throw `HttpException` for an HTTP answer from anywhere in the pipeline:

```php
throw new HttpException(404, "User {$id} not found.");
throw new HttpException(401, headers: ['www-authenticate' => 'Bearer']);
```

The response is `{"error": "<message>"}` with that status and headers. Without a message, the standard
reason phrase is used (`{"error":"Unauthorized"}`). The message is shown to the client, so write it for them.

Any other exception is a 500 with the fixed message `Internal Server Error`; its own message and trace go
to the log, never to the client, unless the app runs in debug mode:

```php
$app->get('/report', static fn(): never => throw new RuntimeException('db password is hunter2'));
// GET /report → 500 {"error":"Internal Server Error"}
```

See [failure handling](/reference/security#failure-handling) for everything else.

## Worker mode

In a [worker](/guide/runtimes) the app boots once and serves many requests, so an object that outlives a
request must not keep that request's data. A controller or invokable handler named by class is autowired: the
container builds it anew for every request, and it is safe. The mistake is registering it with
`$container->set()`, which makes one instance serve every request, remembering the first caller.

Keep per-request data in locals and arguments, or on the request as an attribute. The
[container](/guide/container#worker-mode) lists what lives how long;
[worker mode pitfalls](/frankenphp/#worker-mode-pitfalls) has the rest.
