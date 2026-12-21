# plumberphp/core

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/core)](https://packagist.org/packages/plumberphp/core)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/core)](https://packagist.org/packages/plumberphp/core/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/core/php)](https://packagist.org/packages/plumberphp/core)
[![License](https://img.shields.io/packagist/l/plumberphp/core)](LICENSE)

A small, strictly typed PHP 8.5 micro-framework for JSON APIs. A request comes in, your handler returns an
array, the client gets JSON. It has its own PSR-7/PSR-17 messages, PSR-15 middleware, a PSR-11 container and
a PSR-3 logger, and no views, sessions or ORM. Anything that needs a PHP extension, a server or a dependency
of its own is a separate package, plugged in with `$app->extend()`.

```sh
composer require plumberphp/core
```

It needs PHP 8.5 (the `uri` extension is part of it).

## A first app

An app is an `App`, some routes, and a runtime that feeds it requests. `$app->run()` serves it with `SapiRuntime`,
one request per script run (php-fpm, PHP's built-in server).

```php
<?php // public/index.php

declare(strict_types=1);

use Plumber\{App, Http\Enum\Status, Http\Exception\HttpException, Middleware\JsonBodyParser};
use Psr\Http\Message\ServerRequestInterface as Request;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

$app->middleware(JsonBodyParser::class);

$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$orders = [1 => ['id' => 1, 'item' => 'tea']];
$app->get('/orders/{id:\d+}', static fn(int $id): array => $orders[$id]
    ?? throw new HttpException(Status::NotFound, "Order {$id} does not exist."));
$app->post('/echo', static fn(Request $request): array => (array) $request->getParsedBody());

$app->run();
```

```sh
php -S localhost:8080 -t public
curl -s localhost:8080/hello/ada          # {"message":"Hello, ada!"}
curl -s localhost:8080/orders/1           # {"id":1,"item":"tea"}
curl -s localhost:8080/orders/2           # 404 {"error":"Order 2 does not exist."}
curl -s localhost:8080/orders/x           # 404 {"error":"Not Found"}: `x` does not match \d+
curl -s -X DELETE localhost:8080/hello    # 405 {"error":"Method Not Allowed"}, header Allow: GET, HEAD
curl -s -X POST -H 'Content-Type: application/json' -d '{"a":1}' localhost:8080/echo   # {"a":1}
```

- `{name?}` is an optional path parameter, `{id:\d+}` has a regex constraint. A handler parameter with the same
  name receives the value, cast to its type (`int`, `float`, `bool`, a backed enum).
- A handler returns an array or `JsonSerializable` (JSON), a string (text), `null` (204) or a PSR-7 response.
  Throwing an `HttpException` answers with its status and message.
- Middleware is code that runs around every request. `JsonBodyParser` decodes a JSON body into
  `$request->getParsedBody()`; it answers 413 above 128 KiB and 400 for malformed or deeply nested JSON.
- `debug: true` adds the exception class, message and trace to error responses. Leave it off on a public server.

## Expected failures are values

A taken name or an empty title is not an exception. Code that can fail returns a
[`Result`](https://github.com/plumberphp/result-php) (core depends on it), and the controller maps each error
to a status. Services are asked for by interface; the container injects what you bound.

```php
use Plumber\{App, Container\Container, Http\Enum\Status, Http\Responder, Middleware\JsonBodyParser, Result\Result};
use Psr\{Http\Message\ResponseInterface as Response, Http\Message\ServerRequestInterface as Request};

use function Plumber\{Result\err, Result\ok};

enum NoteError
{
    case Blank;
    case Taken;
}

interface NoteStoreInterface
{
    /** @return Result<string, NoteError> */
    public function add(string $title): Result;
}

final class MemoryNoteStore implements NoteStoreInterface // demo only: a real store writes to a database
{
    /** @var array<string, true> */
    private array $titles = [];

    public function add(string $title): Result
    {
        if ($title === '') {
            return err(NoteError::Blank);
        }

        if (isset($this->titles[$title])) {
            return err(NoteError::Taken);
        }

        $this->titles[$title] = true;

        return ok($title);
    }
}

final readonly class NoteController
{
    public function __construct(
        private NoteStoreInterface $notes,
        private Responder $respond,
    ) {}

    public function store(Request $request): Response
    {
        $input = $request->getParsedBody();
        $title = is_array($input) && is_string($input['title'] ?? null) ? trim($input['title']) : '';

        return $this->notes->add($title)->match(
            ok: fn(string $title) => $this->respond->json(['title' => $title], Status::Created),
            err: fn(NoteError $e) => $this->respond->json(
                ['error' => $e->name],
                $e === NoteError::Blank ? Status::UnprocessableContent : Status::Conflict,
            ),
        );
    }
}

$container = new Container();
$container->set(NoteStoreInterface::class, static fn(): NoteStoreInterface => new MemoryNoteStore());

$app = new App($container);
$app->middleware(JsonBodyParser::class);
$app->post('/notes', [NoteController::class, 'store']);
```

`App` is a PSR-15 handler, so you can call it without a server. This sends the three requests in one process:

```php
use Plumber\Http\Factory\HttpFactory;

$factory = new HttpFactory();

foreach (['{"title":"milk"}', '{"title":"milk"}', '{"title":" "}'] as $json) {
    $response = $app->handle(
        $factory->createServerRequest('POST', '/notes')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($factory->createStream($json)),
    );

    echo $response->getStatusCode(), ' ', $response->getBody(), "\n";
}
```

```text
201 {"title":"milk"}
409 {"error":"Taken"}
422 {"error":"Blank"}
```

The second answer is `409` only because one process served both requests and `MemoryNoteStore` remembered the
first. Under `SapiRuntime` every request is a new process, so a repeat would be `201`: a real store writes to a
database.

Defects, such as a bug or a lost database, are exceptions: the app logs them and answers
`500 {"error":"Internal Server Error"}`. The message goes to the log, and into the response only when `debug` is on.

## Worker mode: one pitfall

A runtime such as `plumberphp/frankenphp` boots the app once and serves many requests from the same memory.
Everything you `set()` in the container, and every `static` property, lives as long as the worker. So request
data belongs on the request, never in a shared service.

```php
use Plumber\App;
use Psr\{Http\Message\ServerRequestInterface as Request, Http\Server\RequestHandlerInterface as Handler};

final class CurrentUser
{
    public ?string $id = null;
}

// Wrong: the service outlives the request. A request without a token still sees the previous user.
$app = new App();
$container = $app->container;
$container->set(CurrentUser::class, static fn(): CurrentUser => new CurrentUser());
$app->middleware(static function (Request $request, Handler $next) use ($container) {
    $token = $request->getHeaderLine('Authorization');
    if ($token !== '') {
        $container->get(CurrentUser::class)->id = $token;
    }

    return $next->handle($request);
});
$app->get('/me', static fn(CurrentUser $user): array => ['user' => $user->id]);
```

```php
use Plumber\App;
use Psr\{Http\Message\ServerRequestInterface as Request, Http\Server\RequestHandlerInterface as Handler};

// Right: put it on the request; it is gone when the request is.
$app = new App();
$app->middleware(static function (Request $request, Handler $next) {
    $token = $request->getHeaderLine('Authorization');

    return $next->handle($token === '' ? $request : $request->withAttribute('user', $token));
});
$app->get('/me', static fn(Request $request): array => ['user' => $request->getAttribute('user')]);
```

Send two requests to `/me` in one process, the first with `Authorization: ada`, the second without. The wrong
version answers `{"user":"ada"}` both times, the right one `{"user":"ada"}` then `{"user":null}`. `SapiRuntime`
hides this bug because every request boots a new process; a worker exposes it.

## More

- Docs, with the routing, handler, middleware and container rules: [plumberphp.dev](https://plumberphp.dev/).
- Extensions: [events](https://plumberphp.dev/events/) (PSR-14),
  [database](https://plumberphp.dev/database/) (Result-based PDO layer),
  [frankenphp](https://plumberphp.dev/frankenphp/) (worker runtime), [mcp](https://plumberphp.dev/mcp/)
  (lets a coding agent ask the running app about its routes and services).
- Coding agents: the `plumber-php` skill in `skills/plumber-php` teaches them the framework's rules.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/core`).
Issues and pull requests go there.
