---
description: "Recipes: send a request without a server, a health check, input validation and a duplicate as a 409."
---

# Requests and validation

Build a request by hand, check input before it reaches the database, and turn a constraint violation into a 409. The snippets go in `bootstrap.php` after `$app = new App($container)`; the `use` lines and the classes the page leaves to you are listed on [Recipes](/guide/examples).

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

Every recipe can be tried this way. Requests are immutable: each `with…()` returns a new one.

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
later probe reconnects (see [long-lived workers](/database/production#long-lived-workers)).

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
[Database](/database/errors#a-repository) for the same mapping inside a repository.
