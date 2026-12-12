---
description: "Recipes: send a request without a server, health check, input validation, a duplicate as a 409, bearer tokens, per-request state in workers, CORS, timing, ETags, uploads, events, SSE and WebSockets, a realtime collection."
---

# Examples

Each recipe is one problem and a snippet for `bootstrap.php`, after `$app = new App($container)`. Names
the page doesn't define (`ArticleRepository`, `MailerInterface`, `User`, `UserRepository`) stand for your
own classes. The [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) puts several recipes
together; [API patterns](/guide/api-patterns) walks through its `/v1` API (JSON:API, pagination, idempotency,
rate limits, webhooks, a state machine).

The snippets leave out the `use` lines of these core and PSR classes. A class from another package comes
with its `use` line.

```php
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Stream;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
```

[[toc]]

## Send a request without a server

`App` is a PSR-15 request handler: `handle()` takes a request and returns a response. A web server only
builds the request and sends the response (see [Runtimes](/guide/runtimes)), so a test or a script can do
both itself, with no server running.

```php
$app->get('/ping', static fn(): string => 'pong');

$request = new HttpFactory()->createServerRequest('GET', '/ping');
$response = $app->handle($request);

echo $response->getStatusCode();  // 200
echo $response->getBody();        // pong
```

A string is sent as `text/plain`, an array as JSON, `null` as `204` (see
[Handlers and responses](/guide/handlers)). A request with a body and a header:

```php
$request = new HttpFactory()->createServerRequest('POST', '/contact')
    ->withHeader('Content-Type', 'application/json')
    ->withBody(Stream::fromString('{"email":"ada@example.com","message":"Hello"}'));
```

Every recipe below can be tried this way. Requests are immutable: each `with…()` returns a new one.

## Health check

A probe for the load balancer: 200 when the database answers, 503 when it doesn't.

```php
use Plumber\Database\Contract\DatabaseInterface;

$app->get('/health', static function (DatabaseInterface $db, Responder $respond): ResponseInterface {
    try {
        $db->fetchOne('SELECT 1')->unwrap();
    } catch (Throwable) {
        return $respond->json(['status' => 'down', 'database' => 'unreachable'], 503);
    }

    return $respond->json(['status' => 'ok']);
});
```

`DatabaseInterface` comes from the container: bind it once in the composition root (see
[Database](/database/)). In a worker the connection lives across requests; a lost one is dropped, so a
later probe reconnects (see [long-lived workers](/database/#long-lived-workers)).

The `catch` is what makes a down database a 503. Without it the exception reaches `ErrorMiddleware`,
which answers `500 {"error":"Internal Server Error"}` and logs it.

## Validating input

Return the errors, don't throw them: a 422 is an answer, not a failure.

```php
$app->middleware(JsonBodyParser::class);

$app->post('/contact', static function (ServerRequestInterface $request, Responder $respond): ResponseInterface {
    $input = (array) $request->getParsedBody();
    $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
    $message = is_string($input['message'] ?? null) ? trim($input['message']) : '';

    $errors = array_filter([
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? 'A valid email is required.' : null,
        'message' => $message === '' ? 'A message is required.' : null,
    ]);

    return $errors === []
        ? $respond->json(['received' => true], 202)
        : $respond->json(['errors' => $errors], 422);
});
```

`JsonBodyParser` fills `getParsedBody()` from a body sent as `application/json`; without that header the
handler gets no parsed body. It answers a body that isn't valid JSON with a 400 and one over its size
limit (128 KiB by default) with a 413, before your handler runs. Check each value's type (`is_string`):
JSON lets a client send an array where you expect text.

When the checks grow, move them into a class that returns a `Result`, so the handler can't forget the
failure case (the example app's `NewUser::fromInput()` does this):

```php
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

final readonly class Contact
{
    private function __construct(
        public string $email,
        public string $message,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     * @return Result<self, array<string, string>>
     */
    public static function fromInput(array $input): Result
    {
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        $message = is_string($input['message'] ?? null) ? trim($input['message']) : '';

        $errors = array_filter([
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? 'A valid email is required.' : null,
            'message' => $message === '' ? 'A message is required.' : null,
        ]);

        return $errors === [] ? ok(new self($email, $message)) : err($errors);
    }
}

$app->post('/contact', static fn(ServerRequestInterface $request, Responder $respond): ResponseInterface
    => Contact::fromInput((array) $request->getParsedBody())->match(
        ok: static fn(Contact $contact): ResponseInterface => $respond->json(['received' => true], 202),
        err: static fn(array $errors): ResponseInterface => $respond->json(['errors' => $errors], 422),
    ));
```

## A duplicate is a 409

A database constraint (a unique email) failing is an expected outcome, so `execute()` returns it as an
`Err(ConstraintViolation)` instead of throwing. Turn it into the answer the client should get:

```php
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\ConstraintViolation;

$app->post('/subscribers', static function (
    ServerRequestInterface $request,
    DatabaseInterface $db,
    Responder $respond,
): ResponseInterface {
    $email = ((array) $request->getParsedBody())['email'] ?? null;
    if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return $respond->json(['errors' => ['email' => 'A valid email is required.']], 422);
    }

    return $db->execute(
        <<<'SQL'
            INSERT INTO
              subscribers (email)
            VALUES
              (:email)
            SQL,
        ['email' => $email],
    )->match(
        ok: static fn(): ResponseInterface => $respond->json(['id' => (int) $db->lastInsertId()], 201),
        err: static fn(ConstraintViolation $_): ResponseInterface => $respond->json(
            ['error' => 'Already subscribed.'],
            409,
        ),
    );
});
```

The violation's own message comes from the driver and can quote the rejected value and the key name, so
it is for logs: the client gets a message of yours. The same `Err` covers any constraint (a `NOT NULL`, a
foreign key), so validate what you can first, as above, and keep the 409 for the constraint you mean. Bad
SQL or a dead server is not an `Err`: it throws, and `ErrorMiddleware` answers a logged 500. See
[Database](/database/#a-repository) for the same mapping inside a repository.

## Bearer token on a group of routes

```php
final readonly class RequireBearerToken implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter] private string $token,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $given = preg_replace('/^Bearer\s+/i', '', $request->getHeaderLine('Authorization'), count: $count);
        if ($count !== 1 || $this->token === '' || !hash_equals($this->token, (string) $given)) {
            throw new HttpException(401, headers: ['WWW-Authenticate' => 'Bearer']);
        }

        return $handler->handle($request);
    }
}

$app->container->set(RequireBearerToken::class, static fn(): RequireBearerToken => new RequireBearerToken(
    (string) getenv('API_TOKEN'),
));

$app->group('/admin', static function (Router $routes): void {
    $routes->get('/stats', static fn(): array => ['users' => 42]);
}, middleware: [RequireBearerToken::class]);
```

A request without a valid token gets `401` with `WWW-Authenticate: Bearer` and never reaches `/stats`.
`hash_equals()` compares in constant time, and an empty configured token refuses everyone instead of
accepting an empty header. The class name is resolved from the container only when a request reaches
the group; the factory exists because a token is configuration, which the container can't autowire.

## Know who is calling

With one token per client, the middleware can also tell the handler which client called. That answer is
for this request only, so it travels on the request as an attribute.

```php
final readonly class Authenticate implements MiddlewareInterface
{
    public const string CLIENT = 'client';

    /** @param array<string, string> $tokens client name => token */
    public function __construct(
        #[\SensitiveParameter] private array $tokens,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $given = preg_replace('/^Bearer\s+/i', '', $request->getHeaderLine('Authorization'), count: $count);

        foreach ($this->tokens as $client => $token) {
            if ($count === 1 && $token !== '' && hash_equals($token, (string) $given)) {
                return $handler->handle($request->withAttribute(self::CLIENT, $client));
            }
        }

        throw new HttpException(401, headers: ['WWW-Authenticate' => 'Bearer']);
    }
}

$app->container->set(Authenticate::class, static fn(): Authenticate => new Authenticate([
    'billing' => (string) getenv('BILLING_TOKEN'),
    'reports' => (string) getenv('REPORTS_TOKEN'),
]));

$app->group('/v1', static function (Router $routes): void {
    $routes->get('/whoami', static fn(ServerRequestInterface $request): array => [
        'client' => $request->getAttribute(Authenticate::CLIENT),
    ]);
}, middleware: [Authenticate::class]);
```

::: warning Worker mode
Under [FrankenPHP](/frankenphp/) one worker handles thousands of requests, and the container builds
`Authenticate` once. A `private ?string $client` set in `process()` would still hold the previous
caller's name when the next request starts; a `static` property would too. `readonly` turns the
property version into an error on the second write instead of a quiet leak. Keep what belongs to one
request on the request.
:::

## CORS

Global middleware, so it also answers the preflight `OPTIONS` before routing (no route needed):

```php
final readonly class Cors implements MiddlewareInterface
{
    /** @param list<string> $origins */
    public function __construct(
        private array $origins,
        private ResponseFactoryInterface $responses,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $preflight = $request->getMethod() === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method');
        $response = $preflight
            ? $this->responses->createResponse(204)
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE')
                ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
                ->withHeader('Access-Control-Max-Age', '600')
            : $handler->handle($request);

        $origin = $request->getHeaderLine('Origin');
        if (in_array($origin, $this->origins, strict: true)) {
            $response = $response->withHeader('Access-Control-Allow-Origin', $origin);
        }

        return $response->withAddedHeader('Vary', 'Origin');
    }
}

$app->container->set(Cors::class, static fn(Container $c): Cors => new Cors(
    ['https://app.example.com'],
    $c->make(ResponseFactoryInterface::class),
));
$app->outerMiddleware(Cors::class);
```

An origin that isn't in the list gets no `Access-Control-Allow-Origin`, so the browser blocks the
response. `outerMiddleware()` puts it outside `ErrorMiddleware`, so error responses (a 404, a thrown
`HttpException`, a 500) carry the CORS headers too and the browser lets the client read them. With
`middleware()` instead, they would carry none.

## Timing header

A closure is middleware too; `Server-Timing` shows up in the browser's network panel.

```php
$app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
    $start = hrtime(true);
    $response = $next->handle($request);

    return $response->withHeader('Server-Timing', sprintf('app;dur=%.2f', (hrtime(true) - $start) / 1e6));
});
```

A local variable such as `$start` is per call, so it is safe in a worker. For the same reason as the
CORS headers, an error response has no `Server-Timing`.

## Conditional GET with an ETag

The client sends back the ETag it has; an unchanged resource is a body-less 304.

```php
$app->get('/articles/{id:\d+}', static function (
    int $id,
    ServerRequestInterface $request,
    ArticleRepository $articles,
    Responder $respond,
): ResponseInterface {
    $article = $articles->find($id) ?? throw new HttpException(404);
    $etag = '"' . hash('xxh128', json_encode($article, JSON_THROW_ON_ERROR)) . '"';

    // Weak comparison: a proxy may hand our tag back as W/"…". `*` matches any resource that exists.
    $known = array_map(
        static fn(string $tag): string => str_starts_with($tag = trim($tag), 'W/') ? substr($tag, 2) : $tag,
        explode(',', $request->getHeaderLine('If-None-Match')),
    );
    if (in_array($etag, $known, strict: true) || in_array('*', $known, strict: true)) {
        return $respond->noContent()
            ->withStatus(304)
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'no-cache');
    }

    return $respond->json($article, headers: ['ETag' => $etag, 'Cache-Control' => 'no-cache']);
});
```

`{id:\d+}` limits the route to digits, and `int $id` receives the value already cast. A missing article
is `throw new HttpException(404)`, answered as `{"error":"Not Found"}`.

`Cache-Control: no-cache` makes clients revalidate every time, which costs one cheap 304 instead of the
whole body; a 304 repeats it, and the `ETag`, so a cache keeps both.

## Image upload

Trust nothing the client says about the file: not its name, not its type.

```php
$app->post('/avatars', static function (ServerRequestInterface $request, Responder $respond): ResponseInterface {
    $file = $request->getUploadedFiles()['avatar'] ?? null;
    if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
        throw new HttpException(400, 'Send one file as "avatar".');
    }

    $size = $file->getSize();
    if ($size === null || $size > 2 * 1024 * 1024) {
        throw new HttpException(413, 'The image must be at most 2 MiB.');
    }

    // The type from the file's first bytes, not from the client's Content-Type.
    $extension = match (new finfo(FILEINFO_MIME_TYPE)->buffer($file->getStream()->read(4096))) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => throw new HttpException(422, 'Send a PNG, JPEG or WebP image.'),
    };

    $name = bin2hex(random_bytes(16)) . ".{$extension}"; // never the client's file name
    $file->moveTo("/srv/uploads/{$name}");

    return $respond->json(['file' => $name], 201);
});
```

A file that fails a check is answered with the matching 4xx and never written. A file from `$_FILES` is
moved with `move_uploaded_file()` and read only if `is_uploaded_file()` says PHP received it for this
request. Keep the upload directory outside the web root, or serve it without PHP. PHP's own
`upload_max_filesize` and `post_max_size` cap what arrives at all: a larger upload reaches the handler as
an error code or as no file, and the first check answers both with a 400.

## Side effects as events

Keep the welcome email out of the registration code: dispatch an event, let a listener react.

```php
use Plumber\Events\Events;

final readonly class UserRegistered
{
    public function __construct(public User $user) {}
}

final readonly class SendWelcomeEmail
{
    public function __construct(private MailerInterface $mailer) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->user->email, 'Welcome!');
    }
}

$app->extend($events = new Events());
$events->listen(UserRegistered::class, SendWelcomeEmail::class);

$app->post('/users', static function (
    ServerRequestInterface $request,
    UserRepository $users,
    EventDispatcherInterface $dispatcher,
): array {
    $user = $users->add((array) $request->getParsedBody());
    $dispatcher->dispatch(new UserRegistered($user));

    return ['id' => $user->id];
});
```

`SendWelcomeEmail` is built by the container only when a user registers. Listeners run synchronously,
so a slow mailer slows the request; hand slow work to a queue from the listener.

A listener that throws stops the ones after it, and the exception reaches `ErrorMiddleware`: a 500. To keep
a failing side effect from failing the request, catch it around `dispatch()`; [Events](/events/#failures)
shows how.

## Server-Sent Events and WebSockets

Both live in the [example app](https://github.com/plumberphp/plumber/tree/main/examples/app).

**SSE** is a plain route that returns a streamed body: `EventController::stream()` hands
`new Response(body: new EventStream($generator))` back, and `SapiEmitter` writes each event as the generator
yields it. `EventStream` flushes the previous event before it asks the generator for the next one, so a slow
generator never holds back what is already produced. It flushes PHP's output buffer too (`ob_flush()`):
`output_buffering`, on in most images (4096 bytes in serversideup/php), would otherwise hold every event until the
stream ends, since `flush()` alone only reaches the server. The route holds its PHP worker for as long as the stream
runs, so cap it (the example stops after `?count=` events) and size the worker pool for it. Try
`curl -N localhost:8080/events`.

**WebSockets** need a process that owns sockets, which a request-per-worker runtime (php-fpm, FrankenPHP) is
not. `examples/app/bin/ws-server.php` is a dependency-free server (`stream_select()`, no extension) that serves two
formats on one port: `/json` speaks JSON in text frames, `/cbor` speaks [CBOR](https://cbor.io) in binary
frames only and closes a client that sends a text frame (1003). `php examples/app/bin/ws-client.php cbor hello`
sends one message and prints the broadcast; for the same message CBOR is about 30% smaller than JSON on the
wire. Put it behind your proxy's WebSocket upgrade, next to the HTTP app.

<ProjectTree tree="realtime" initial="examples/app/src/Realtime/WebSocket/Endpoint.php" />

## A realtime collection

A Firebase-style live list needs three things: a snapshot to start from, writes that other clients see, and a feed
of changes that resumes after a dropped connection. The example app has all three at `/live`; open it in two
windows. Nothing here is a new package, just a route, a table and a page.

::: tip Try it
```sh
cd examples/app
docker compose down -v   # first time only: MariaDB applies database/002_tasks.sql on an empty volume
docker compose up --build
```

Open `http://localhost:8080/live` in two windows, change a task in one and watch the other. To see the raw
feed, run `curl -N 'localhost:8080/api/tasks/stream?cursor=0'` in a terminal.
:::

Every write goes through `PdoTaskRepository`, which updates the row and appends a row to the `changes` table in
**one transaction**, under `DatabaseInterface::lock()`. The lock matters: an auto-increment `seq` is handed out on
insert, not on commit, so two concurrent writers could make a higher `seq` visible first and a reader past it would
never see the lower one. One writer at a time makes commit order the `seq` order.

`GET /api/tasks/stream` is an SSE route that tails that table. The cursor is `Last-Event-ID` (a reconnecting
`EventSource` sends it) or `?cursor=`; `GET /api/tasks` returns the snapshot together with the cursor to continue
from. A client that asks for a cursor the database has never reached (it was wiped) gets a `reset` event and loads a
snapshot again. Each stream lives about a minute and the browser reconnects with the id of the last event, so a
worker is never tied up for long and nothing is lost in the gap. Writes are `PUT /api/tasks/{id}` with the
`rev` the client saw (0 creates): a stale one is a `409` that carries the current task.

The client is plain ES modules, no build step and no framework (`examples/app/public/live/`):

- `index.html` preloads what the first paint needs in parallel: the stylesheet, `modulepreload` for the whole
  module graph, and the snapshot request `app.js` is about to make.
- `lib/collection.js` keeps the server's copy and a map of pending edits; the view is the two merged, so an edit
  shows at once, an unreachable server just leaves it pending, and applying a change twice is harmless because
  changes are compared by revision.
- `lib/feed.js` opens one `EventSource` per browser, not per tab: a Web Lock elects the leader and a
  `BroadcastChannel` hands the changes to the other tabs. Close the leader and the next tab takes over from its
  own cursor.
- `app.js` writes the DOM once per frame, wraps it in a view transition, and closes the stream on `pagehide` so
  the page can enter the back/forward cache.

<ProjectTree tree="live" initial="examples/app/src/Http/Controller/TaskController.php" />

It holds a worker per open stream, like the SSE example above, and polls the table about five times a second.
That is the right size for a demo and a modest number of viewers; past that, put a broker (Redis, Postgres
`LISTEN`) behind the same feed or move it to the WebSocket process.

