<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /v1/users through the real bootstrap.php (exampleApp(), in-memory storage): the JSON:API document shapes, cursor
 * pagination, both error formats and the ETag round trips.
 */
const EXAMPLE_JSON_API = 'application/vnd.api+json';

/**
 * exampleApp() boots with API_KEY=ci-key, which becomes one key with every scope.
 */
function exampleV1(ServerRequestInterface $request, string $key = 'ci-key'): ServerRequestInterface
{
    return $request->withHeader('Authorization', "Bearer {$key}");
}

/**
 * @param array<string, mixed> $attributes
 * @param array<string, string> $headers
 */
function exampleV1Write(App $app, string $method, string $uri, array $attributes, ?string $id = null, array $headers = []): ResponseInterface
{
    $data = ['type' => 'users', 'attributes' => $attributes, ...($id === null ? [] : ['id' => $id])];
    $request = exampleV1(Requests::json($method, $uri, ['data' => $data], EXAMPLE_JSON_API));
    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }

    return exampleSend($app, $request);
}

function exampleV1Seed(App $app, int $count): void
{
    for ($i = 1; $i <= $count; $i++) {
        expect(exampleV1Write($app, 'POST', '/v1/users', ['name' => "User {$i}", 'email' => "user{$i}@example.com"])->getStatusCode())
            ->toBe(201);
    }
}

/**
 * A GET with query parameters as a server would hand them over: in the URI and parsed (PHP's $_GET), both.
 *
 * @param array<string, array<string, int>> $query
 * @param array<string, string> $headers
 */
function exampleV1Get(App $app, string $path, array $query = [], array $headers = []): ResponseInterface
{
    $uri = $query === [] ? $path : $path . '?' . http_build_query($query, encoding_type: PHP_QUERY_RFC3986);

    return exampleSend($app, exampleV1(Requests::make('GET', $uri, $headers))->withQueryParams($query));
}

/**
 * @return list<string>
 */
function exampleV1Ids(ResponseInterface $response): array
{
    /** @var array{data: list<array{id: string}>} $document */
    $document = Requests::decode($response);

    return array_column($document['data'], 'id');
}

describe('/v1/users', function (): void {
    it('creates a user as a JSON:API resource, with Location and ETag', function (): void {
        $response = exampleV1Write(exampleApp(), 'POST', '/v1/users', ['name' => 'Ada', 'email' => 'ada@example.com']);

        expect($response->getStatusCode())->toBe(201)
            ->and($response->getHeaderLine('Content-Type'))->toBe(EXAMPLE_JSON_API)
            ->and($response->getHeaderLine('Location'))->toBe('/v1/users/1')
            ->and($response->getHeaderLine('ETag'))->toBe('"1"')
            ->and(Requests::decode($response))->toMatchArray([
                'jsonapi' => ['version' => '1.1'],
                'data' => [
                    'type' => 'users',
                    'id' => '1',
                    'attributes' => ['name' => 'Ada', 'email' => 'ada@example.com', 'status' => 'active', 'createdAt' => Requests::decode($response)['data']['attributes']['createdAt']],
                    'links' => ['self' => '/v1/users/1'],
                ],
            ]);
    });

    it('pages with cursors: next and prev links, no page past either end', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 5);

        $first = exampleV1Get($app, '/v1/users', ['page' => ['size' => 2]]);
        /** @var array{links: array<string, string|null>, meta: array<string, mixed>} $document */
        $document = Requests::decode($first);

        expect(exampleV1Ids($first))->toBe(['1', '2'])
            ->and($document['links']['prev'])->toBeNull()
            ->and($document['links']['next'])->toBe('/v1/users?page%5Bsize%5D=2&page%5Bafter%5D=2')
            ->and($document['meta'])->toBe(['page' => ['size' => 2]]);

        $last = exampleV1Get($app, '/v1/users', ['page' => ['size' => 2, 'after' => 4]]);
        /** @var array{links: array<string, string|null>} $lastDocument */
        $lastDocument = Requests::decode($last);
        expect(exampleV1Ids($last))->toBe(['5'])
            ->and($lastDocument['links']['next'])->toBeNull()
            ->and($lastDocument['links']['prev'])->toBe('/v1/users?page%5Bsize%5D=2&page%5Bbefore%5D=5');

        $back = exampleV1Get($app, '/v1/users', ['page' => ['size' => 2, 'before' => 5]]);
        expect(exampleV1Ids($back))->toBe(['3', '4']);
    });

    it('names the bad query parameter, in JSON:API errors or problem details', function (): void {
        $app = exampleApp();
        $errors = exampleV1Get($app, '/v1/users', ['page' => ['size' => 500]]);
        $problem = exampleV1Get($app, '/v1/users', ['page' => ['size' => 500]], ['Accept' => 'application/problem+json']);

        expect($errors->getStatusCode())->toBe(400)
            ->and($errors->getHeaderLine('Content-Type'))->toBe(EXAMPLE_JSON_API)
            ->and(Requests::decode($errors)['errors'])->toBe([[
                'status' => '400',
                'title' => 'Invalid query parameter',
                'detail' => 'page[size] must be between 1 and 100',
                'source' => ['parameter' => 'page[size]'],
            ]])
            ->and($problem->getHeaderLine('Content-Type'))->toBe('application/problem+json')
            ->and(Requests::decode($problem))->toBe([
                'type' => 'about:blank',
                'title' => 'Invalid query parameter',
                'status' => 400,
                'detail' => 'page[size] must be between 1 and 100',
                'instance' => '/v1/users',
                'errors' => [['detail' => 'page[size] must be between 1 and 100', 'source' => ['parameter' => 'page[size]']]],
            ]);
    });

    it('points each invalid attribute at its member, and refuses other media types', function (): void {
        $app = exampleApp();

        $invalid = exampleV1Write($app, 'POST', '/v1/users', ['name' => '', 'email' => 'ada@']);
        $plainJson = exampleSend($app, exampleV1(Requests::json('POST', '/v1/users', ['data' => []])));

        expect($invalid->getStatusCode())->toBe(422)
            ->and(array_column(Requests::decode($invalid)['errors'], 'source'))->toBe([
                ['pointer' => '/data/attributes/name'],
                ['pointer' => '/data/attributes/email'],
            ])
            ->and($plainJson->getStatusCode())->toBe(415);
    });

    it('answers a wrong type and a taken email with 409, a client id with 403', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $wrongType = exampleSend($app, exampleV1(Requests::json('POST', '/v1/users', ['data' => ['type' => 'posts', 'attributes' => []]], EXAMPLE_JSON_API)));
        $taken = exampleV1Write($app, 'POST', '/v1/users', ['name' => 'Again', 'email' => 'USER1@example.com']);
        $clientId = exampleV1Write($app, 'POST', '/v1/users', ['name' => 'Ada', 'email' => 'ada@example.com'], id: '42');

        expect([$wrongType->getStatusCode(), $taken->getStatusCode(), $clientId->getStatusCode()])->toBe([409, 409, 403])
            ->and(Requests::decode($taken)['errors'][0]['source'])->toBe(['pointer' => '/data/attributes/email']);
    });

    it('sends an ETag and answers 304 to a client that holds the same version', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $fresh = exampleV1Get($app, '/v1/users/1');
        $cached = exampleV1Get($app, '/v1/users/1', headers: ['If-None-Match' => '"1"']);

        expect($fresh->getHeaderLine('ETag'))->toBe('"1"')
            ->and($cached->getStatusCode())->toBe(304)
            ->and((string) $cached->getBody())->toBe('');
    });

    it('changes a user only from the version the client read: 428 without If-Match, 412 when stale', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $missing = exampleV1Write($app, 'PATCH', '/v1/users/1', ['name' => 'Ada'], id: '1');
        $updated = exampleV1Write($app, 'PATCH', '/v1/users/1', ['name' => 'Ada'], id: '1', headers: ['If-Match' => '"1"']);
        $stale = exampleV1Write($app, 'PATCH', '/v1/users/1', ['name' => 'Grace'], id: '1', headers: ['If-Match' => '"1"']);
        $wrongId = exampleV1Write($app, 'PATCH', '/v1/users/1', ['name' => 'Grace'], id: '2', headers: ['If-Match' => '"2"']);

        expect($missing->getStatusCode())->toBe(428)
            ->and($updated->getStatusCode())->toBe(200)
            ->and($updated->getHeaderLine('ETag'))->toBe('"2"')
            ->and(Requests::decode($updated)['data']['attributes'])->toMatchArray(['name' => 'Ada', 'email' => 'user1@example.com'])
            ->and($stale->getStatusCode())->toBe(412)
            ->and($stale->getHeaderLine('ETag'))->toBe('"2"')
            ->and($wrongId->getStatusCode())->toBe(409);
    });

    it('wants an API key, and the scope each route names', function (): void {
        putenv('API_KEYS=reader:read-key:users:read;writer:write-key:users:read users:write');
        $app = exampleApp();
        putenv('API_KEYS');
        $create = static fn(string $key): ResponseInterface => exampleSend($app, exampleV1(
            Requests::json('POST', '/v1/users', ['data' => ['type' => 'users', 'attributes' => ['name' => 'Ada', 'email' => 'ada@example.com']]], EXAMPLE_JSON_API),
            $key,
        ));

        $anonymous = exampleSend($app, Requests::make('GET', '/v1/users'));
        $wrongKey = exampleSend($app, exampleV1(Requests::make('GET', '/v1/users'), 'nope'));
        $reader = $create('read-key');
        $writer = $create('write-key');

        expect($anonymous->getStatusCode())->toBe(401)
            ->and($anonymous->getHeaderLine('WWW-Authenticate'))->toBe('Bearer realm="api"')
            ->and($wrongKey->getHeaderLine('WWW-Authenticate'))->toBe('Bearer realm="api", error="invalid_token"')
            ->and($reader->getStatusCode())->toBe(403)
            ->and($reader->getHeaderLine('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="users:write"')
            ->and(Requests::decode($reader)['errors'][0]['detail'])->toBe('This API key lacks the users:write scope.')
            ->and($writer->getStatusCode())->toBe(201);
    });

    it('renders a 404 from routing inside /v1 as JSON:API too', function (): void {
        $response = exampleV1Get(exampleApp(), '/v1/users/99');

        expect($response->getStatusCode())->toBe(404)
            ->and(Requests::decode($response)['errors'][0])->toMatchArray(['status' => '404', 'detail' => 'User 99 not found.']);
    });
});
