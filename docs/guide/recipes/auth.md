---
description: "Recipes: a bearer token on a group of routes, per-request caller state that is safe in workers, and CORS."
---

# Auth and CORS

Who may call, who is calling, and which browsers may. The snippets go in `bootstrap.php` after `$app = new App($container)`; the `use` lines and the classes the page leaves to you are listed on [Recipes](/guide/examples).

[[toc]]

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
