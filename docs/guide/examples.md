---
description: "Recipes: health check, bearer tokens, CORS, input validation, timing, ETags, uploads, events."
---

# Examples

Small, complete answers to common API problems. Each one runs as is on a fresh `App`; the imports are
left out. The [example app](https://github.com/plumberphp/plumber/tree/main/example) puts several
of them together.

[[toc]]

## Health check

A probe for the load balancer: 200 when the database answers, 503 when it doesn't.

```php
$app->get('/health', static function (DatabaseInterface $db, Responder $respond): ResponseInterface {
    try {
        $db->fetchOne('SELECT 1')->unwrap();
    } catch (Throwable) {
        return $respond->json(['status' => 'down', 'database' => 'unreachable'], 503);
    }

    return $respond->json(['status' => 'ok']);
});
```

`DatabaseInterface` comes from the container (and from the
[plumberphp/database](https://github.com/plumberphp/plumber/tree/main/packages/database) package), so bind it once in the
composition root (see [Database](/database/)). A lost connection is dropped, so the next probe reconnects.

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

`hash_equals()` compares in constant time, and an empty configured token refuses everyone instead of
accepting an empty header. The class name is resolved only when a request reaches the group.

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
$app->middleware(Cors::class);
```

An error thrown below it (a 404, a failed validation) is rendered by `ErrorMiddleware`, which runs
outside every middleware, so error responses carry no CORS headers. If your client must read them, set
the headers in a proxy or in a middleware that catches `HttpException` and renders it itself.

## Validating input

Return the errors, don't throw them: a 422 is an answer, not a failure.

```php
$app->middleware(JsonBodyParser::class);

$app->post('/contact', static function (ServerRequestInterface $request, Responder $respond): ResponseInterface {
    $input = (array) $request->getParsedBody();
    $errors = array_filter([
        'email' => filter_var($input['email'] ?? null, FILTER_VALIDATE_EMAIL) === false
            ? 'A valid email is required.'
            : null,
        'message' => trim((string) ($input['message'] ?? '')) === '' ? 'A message is required.' : null,
    ]);

    return $errors === []
        ? $respond->json(['received' => true], 202)
        : $respond->json(['errors' => $errors], 422);
});
```

`JsonBodyParser` already answers malformed or oversized JSON with a 400 or 413. For anything bigger,
move the checks into a DTO that returns a `Result`, like the example app's `NewUser::fromInput()`.

## Timing header

A closure is middleware too; `Server-Timing` shows up in the browser's network panel.

```php
$app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
    $start = hrtime(true);
    $response = $next->handle($request);

    return $response->withHeader('Server-Timing', sprintf('app;dur=%.2f', (hrtime(true) - $start) / 1e6));
});
```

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

    if ($file->getSize() === null || $file->getSize() > 2 * 1024 * 1024) {
        throw new HttpException(413, 'The image must be at most 2 MiB.');
    }

    // The type from the file's first bytes, not from the client's Content-Type.
    $type = new finfo(FILEINFO_MIME_TYPE)->buffer($file->getStream()->read(4096));
    $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$type]
        ?? throw new HttpException(422, 'Send a PNG, JPEG or WebP image.');

    $name = bin2hex(random_bytes(16)) . ".{$extension}"; // never the client's file name
    $file->moveTo("/srv/uploads/{$name}");

    return $respond->json(['file' => $name], 201);
});
```

A file from `$_FILES` is moved with `move_uploaded_file()` and read only if `is_uploaded_file()` says
PHP received it for this request. Keep the upload directory outside the web root, or serve it without
PHP. PHP's own `upload_max_filesize` and `post_max_size` cap what arrives at all.

## Side effects as events

Keep the welcome email out of the registration code: dispatch an event, let a listener react.

```php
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
so a slow mailer slows the request; hand slow work to a queue from the listener. See
[Events](/events/).
