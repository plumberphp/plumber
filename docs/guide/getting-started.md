---
description: "Install Plumber PHP, write routes, return JSON, handle errors, inject services, avoid the worker-mode pitfall, and tour a complete example project."
---

# Getting started

Plumber PHP is a framework for JSON APIs. A request comes in, your handler returns an array, and the client
gets JSON. There are no views, sessions or ORM. It needs **PHP 8.5**, which includes the `uri` extension
(`plumberphp/database` also needs `pdo`).

## Install

Install it from [Packagist](https://packagist.org/packages/plumberphp/core):

```sh
composer require plumberphp/core
```

Or clone the repository and run the bundled example with Docker, see [Docker](/guide/docker).

## A first app

An app is an `App` object, some routes, and a runtime that feeds it requests. `SapiRuntime` is the one for
php-fpm and PHP's built-in server.

```php
<?php // public/index.php

declare(strict_types=1);

use Plumber\App;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ServerRequestInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

$app->middleware(JsonBodyParser::class);

$app->get('/up', static fn(): array => ['status' => 'ok']);
$app->get('/hello/{name?}', static fn(string $name = 'world'): array => ['message' => "Hello, {$name}!"]);
$app->post('/echo', static fn(ServerRequestInterface $request): array => (array) $request->getParsedBody());

new SapiRuntime()->run($app);
```

- `{name?}` is an optional path parameter. A handler parameter with the same name receives it.
- `JsonBodyParser` is middleware: code that runs around every request. It decodes a JSON body into
  `$request->getParsedBody()`. Without it, `getParsedBody()` only holds form fields.
- `debug` adds exception details to error responses. Leave it off outside development.

Serve it with PHP's built-in server:

```sh
php -S localhost:8080 -t public             # keeps running; use a second terminal for the rest
curl -s localhost:8080/hello/you            # {"message":"Hello, you!"}
curl -s localhost:8080/hello                # {"message":"Hello, world!"}
curl -s -X POST localhost:8080/echo \
  -H 'Content-Type: application/json' -d '{"a":1}'   # {"a":1}
```

## What a handler returns

A handler is a closure, a `[Class::class, 'method']` pair, or an invokable class name. Add these routes to the
same `$app`; what a handler returns decides the response:

```php
use Plumber\Http\Responder;

$app->get('/users/{id}', static fn(int $id): array => ['id' => $id]);         // 200, JSON
$app->get('/ping', static fn(): string => 'pong');                            // 200, text/plain
$app->delete('/users/{id}', static fn(int $id): null => null);                // 204, no body
$app->post('/users', static fn(Responder $respond) => $respond->json(['id' => 7], 201, ['Location' => '/users/7']));
```

The last route asks for a `Responder`, which builds a response when you need a status or headers. Any service
type in a handler's parameters is filled from the [container](/guide/container). See
[Handlers and responses](/guide/handlers) for the full list.

A path parameter arrives cast to the type you declare. `int $id` accepts `7` and turns anything that is not
an integer into a 404 before your handler runs:

```
GET    /users/7     200 {"id":7}
GET    /users/abc   404 {"error":"Not Found"}
GET    /users/042   404 {"error":"Not Found"}
DELETE /users/7     204
PUT    /users       405 {"error":"Method Not Allowed"}, header Allow: POST
```

`/users/042` is a 404 too: only the canonical spelling of an integer converts.

## Errors

Every failure becomes a JSON response with a status. Throw `HttpException` to choose the status and message:

```php
use Plumber\Http\Exception\HttpException;

$app->get('/orders/{id:\d+}', static fn(int $id): never => throw new HttpException(404, "Order {$id} does not exist."));
$app->get('/boom', static fn(): never => throw new RuntimeException('database password is hunter2'));
```

```
GET /orders/5   404 {"error":"Order 5 does not exist."}
GET /boom       500 {"error":"Internal Server Error"}
```

Any other exception is a 500 with a fixed message: the client never sees `hunter2`. The real message and the
stack trace are logged through the PSR-3 logger, which writes to stderr by default. With `debug: true` the
response also carries the exception class, message, file and trace, so never enable it on a public server.

An _expected_ failure, such as a taken email or an empty title, is not an exception. Code that can fail
returns a [result-php](https://plumberphp.github.io/result-php/) `Result`, and the handler maps each outcome
to a response.

## Services and expected failures

The container builds classes from their constructor types. Bind an interface to the class you want with
`set()`, then ask for the interface anywhere:

```php
use Plumber\Result\Result;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Psr\Http\Message\ServerRequestInterface;

use function Plumber\Result\err;
use function Plumber\Result\ok;

enum NoteError
{
    case Blank;
    case Taken;
}

interface NoteStore
{
    /** @return Result<array{id: int, title: string}, NoteError> */
    public function add(string $title): Result;
}

final class MemoryNoteStore implements NoteStore
{
    /** @var list<string> */
    private array $titles = [];

    public function add(string $title): Result
    {
        $title = trim($title);

        return match (true) {
            $title === '' => err(NoteError::Blank),
            in_array($title, $this->titles, true) => err(NoteError::Taken),
            default => ok(['id' => array_push($this->titles, $title), 'title' => $title]),
        };
    }
}

$container = new Container();
$container->set(NoteStore::class, static fn(): NoteStore => new MemoryNoteStore());

$app = new App($container);
$app->middleware(JsonBodyParser::class);

$app->post('/notes', static function (ServerRequestInterface $request, NoteStore $notes, Responder $respond) {
    $title = ((array) $request->getParsedBody())['title'] ?? null;

    return $notes->add(is_string($title) ? $title : '')->match(
        ok: static fn(array $note) => $respond->json($note, 201),
        err: static fn(NoteError $e) => $respond->json(['error' => $e->name], $e === NoteError::Blank ? 422 : 409),
    );
});
```

```
POST /notes {"title":"milk"}   201 {"id":1,"title":"milk"}
POST /notes {"title":"milk"}   409 {"error":"Taken"}
POST /notes {"title":" "}      422 {"error":"Blank"}
POST /notes {"title":          400 {"error":"Malformed or too deeply nested JSON request body."}
```

`match()` forces the handler to answer both cases. The 400 comes from `JsonBodyParser`, which rejects the
body before the handler runs.

The transcript is one `$app` receiving all four requests, as in a test or a worker. Under `php -S` every request
boots a fresh app, `MemoryNoteStore` starts empty, and the second POST would be a 201 too. `set()` shares the
service for as long as the app lives; the next section is about what that costs.

## Going to production: worker mode

A FrankenPHP worker boots the app once and serves many requests, so a service from `set()` outlives the request.
[Worker mode](/guide/worker-mode) shows the bug that causes (per-request state in a shared service), how a test
finds it, and how to split boot from serving so the same app runs under `php -S` and under a worker.


## A complete project

The repository's example is a whole deployable API: the app, both entry scripts, the Docker image, the
Compose files and the database schema. Pick a file to read it; every file shown is the real one from
the repository, read when the docs are built.

<ProjectTree />

`docker compose up` in `examples/app/` runs it on `http://127.0.0.1:8080` in classic mode; the production target serves
the same app from `examples/app/worker.php` (see [Docker](/guide/docker)).

## Next

- [Routing](/guide/routing): paths, constraints, groups, attribute routes
- [Handlers and responses](/guide/handlers): what a handler receives and may return
- [Architecture](/guide/architecture): the request pipeline and where each piece lives
- [Worker mode](/guide/worker-mode): the pitfall and the boot split
- [Runtimes](/guide/runtimes): classic versus worker mode
- [Deployment](/guide/deployment): a SQLite app on Fly.io, from `fly launch` to backups
- [Events](/events/): side effects as PSR-14 events and listeners (`plumberphp/events`)
- [Recipes](/guide/examples): small recipes for auth, CORS, validation, caching, uploads
