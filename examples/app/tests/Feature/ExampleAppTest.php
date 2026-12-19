<?php

declare(strict_types=1);

use Plumber\{App, Tests\Support\ErrorLog, Tests\Support\Requests};
use Psr\{Http\Message\ResponseInterface as Response, Http\Message\ServerRequestInterface as Request};

/**
 * examples/app/bootstrap.php is the composition root the docs show: its route table, middleware order and bindings only
 * run when the whole app handles a request. The example is its own Composer project (examples/app/vendor), so here the
 * bootstrap runs on the root autoloader: the one line that requires its own is dropped. In-memory storage, so no
 * database is needed.
 */
function exampleApp(string $apiKey = 'ci-key'): App
{
    putenv('USER_STORAGE=memory');
    putenv("API_KEY={$apiKey}");

    $source = (string) file_get_contents(__DIR__ . '/../../bootstrap.php');
    $bootstrap = str_replace("require __DIR__ . '/vendor/autoload.php';", '', $source, $count);
    expect($count)->toBe(1);

    $script = tempnam(sys_get_temp_dir(), 'example-bootstrap-');
    expect($script)->toBeString();
    file_put_contents($script, $bootstrap);

    try {
        $app = require $script;
    } finally {
        unlink($script);
    }

    return $app;
}

/**
 * The registration listener logs through error_log(): capture it so it neither clutters the test output nor goes
 * unchecked.
 *
 * @param-out string $log
 */
function exampleSend(App $app, Request $request, ?string &$log = null): Response
{
    $response = null;
    $log = ErrorLog::capture(static function () use ($app, $request, &$response): void {
        $response = $app->handle($request);
    });
    expect($response)->toBeInstanceOf(Response::class);

    return $response;
}

function exampleRegister(App $app, string $name, string $email): Response
{
    return exampleSend($app, Requests::json('POST', '/users', ['name' => $name, 'email' => $email]));
}

function exampleDelete(App $app, int $id, string $authorization = ''): Response
{
    $headers = $authorization === '' ? [] : ['Authorization' => $authorization];

    return exampleSend($app, Requests::make('DELETE', "/admin/users/{$id}", $headers));
}

afterEach(function (): void {
    putenv('USER_STORAGE');
    putenv('API_KEY');
});

describe('the example app', function (): void {
    it('registers a user: 201, where to find it, and a log line from the UserRegistered listener', function (): void {
        $app = exampleApp();

        $response = exampleSend(
            $app,
            Requests::json('POST', '/users', ['name' => '  Ada  ', 'email' => 'ada@example.com']),
            $log,
        );

        expect($response->getStatusCode())->toBe(201);
        expect($response->getHeaderLine('location'))->toBe('/users/1');
        expect(Requests::decode($response))->toMatchArray(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
        expect($log)->toContain('User 1 registered.');
    });

    it('answers 422 with the failing fields, and stores nothing', function (): void {
        $app = exampleApp();

        $response = exampleSend($app, Requests::json('POST', '/users', ['name' => '', 'email' => 'nope']));

        expect($response->getStatusCode())->toBe(422);
        expect(array_keys(Requests::decode($response)['errors']))->toBe(['name', 'email']);
        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/users')))['data'])->toBe([]);
    });

    it('answers 422 when the body is not a JSON object', function (): void {
        $response = exampleSend(exampleApp(), Requests::json('POST', '/users', ['Ada', 'ada@example.com']));

        expect($response->getStatusCode())->toBe(422);
    });

    it('answers 409 for an email that is taken, whatever its case', function (string $again): void {
        $app = exampleApp();
        expect(exampleRegister($app, 'Ada', 'ada@example.com')->getStatusCode())->toBe(201);

        $response = exampleRegister($app, 'Other Ada', $again);

        expect($response->getStatusCode())->toBe(409);
        expect(Requests::decode($response)['error'])->toBe("{$again} is already registered.");
    })->with(['ada@example.com', 'ADA@EXAMPLE.COM']);

    it('shows a user and answers 404 for an unknown one', function (): void {
        $app = exampleApp();
        exampleRegister($app, 'Ada', 'ada@example.com');

        $found = exampleSend($app, Requests::make('GET', '/users/1'));
        $missing = exampleSend($app, Requests::make('GET', '/users/99'));

        expect($found->getStatusCode())->toBe(200);
        expect(Requests::decode($found)['email'])->toBe('ada@example.com');
        expect($missing->getStatusCode())->toBe(404);
    });

    it('lists users 50 at a time, with a link to the next page', function (): void {
        $app = exampleApp();
        foreach (range(1, 51) as $n) {
            exampleRegister($app, "User {$n}", "user{$n}@example.com");
        }

        $first = Requests::decode(exampleSend($app, Requests::make('GET', '/users')));
        $second = Requests::decode(exampleSend($app, Requests::make('GET', '/users')->withQueryParams(['after' => '50'])));

        expect($first['data'])->toHaveCount(50);
        expect($first['data'][0]['id'])->toBe(1);
        expect($first['next'])->toBe('/users?after=50');
        expect(array_column($second['data'], 'id'))->toBe([51]);
        expect($second['next'])->toBeNull();
    });

    it('answers 400 when the after parameter is not a non-negative integer', function (string $after): void {
        $response = exampleSend(exampleApp(), Requests::make('GET', '/users')->withQueryParams(['after' => $after]));

        expect($response->getStatusCode())->toBe(400);
    })->with(['text' => ['abc'], 'negative' => ['-1'], 'fraction' => ['1.5']]);

    it('keeps DELETE /admin/users/{id} behind the API key', function (string $authorization): void {
        $app = exampleApp();
        exampleRegister($app, 'Ada', 'ada@example.com');

        $response = exampleDelete($app, 1, $authorization);

        expect($response->getStatusCode())->toBe(401);
        expect($response->getHeaderLine('www-authenticate'))->toBe('Bearer');
        expect(exampleSend($app, Requests::make('GET', '/users/1'))->getStatusCode())->toBe(200);
    })->with([
        'no key' => [''],
        'a wrong key' => ['Bearer nope'],
    ]);

    it('deletes a user with the API key: 204 once, then 404', function (): void {
        $app = exampleApp();
        exampleRegister($app, 'Ada', 'ada@example.com');

        expect(exampleDelete($app, 1, 'Bearer ci-key')->getStatusCode())->toBe(204);
        expect(exampleDelete($app, 1, 'Bearer ci-key')->getStatusCode())->toBe(404);
        expect(exampleSend($app, Requests::make('GET', '/users/1'))->getStatusCode())->toBe(404);
    });

    it('refuses every admin request while no API_KEY is configured', function (): void {
        $app = exampleApp('');

        expect(exampleDelete($app, 1, 'Bearer ')->getStatusCode())->toBe(401);
    });

    it('stamps each response with a request id: the incoming one if it is well formed', function (): void {
        $app = exampleApp();

        $own = exampleSend($app, Requests::make('GET', '/', ['X-Request-Id' => 'abc-123']));
        $generated = exampleSend($app, Requests::make('GET', '/', ['X-Request-Id' => 'not valid!']));

        expect($own->getHeaderLine('x-request-id'))->toBe('abc-123');
        expect(Requests::decode($own))->toBe(['name' => 'plumber', 'request_id' => 'abc-123']);
        expect($generated->getHeaderLine('x-request-id'))->toMatch('/^[0-9a-f]{16}$/');
        expect(Requests::decode($generated)['request_id'])->toBe($generated->getHeaderLine('x-request-id'));
    });

    it('echoes an incoming request id of 64 characters and replaces one of 65', function (): void {
        $app = exampleApp();

        $longest = exampleSend($app, Requests::make('GET', '/', ['X-Request-Id' => str_repeat('a', 64)]));
        $tooLong = exampleSend($app, Requests::make('GET', '/', ['X-Request-Id' => str_repeat('a', 65)]));

        expect($longest->getHeaderLine('x-request-id'))->toBe(str_repeat('a', 64));
        expect($tooLong->getHeaderLine('x-request-id'))->toMatch('/^[0-9a-f]{16}$/');
    });

    it('answers the closure and attribute routes of the home page', function (): void {
        $app = exampleApp();

        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/up'))))->toBe(['status' => 'ok']);
        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/hello'))))->toBe(['message' => 'Hello, world!']);
        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/hello/Ada'))))->toBe(['message' => 'Hello, Ada!']);
        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/time/unix')))['format'])->toBe('unix');
        expect(exampleSend($app, Requests::make('GET', '/time/nope'))->getStatusCode())->toBe(404);
    });
});

describe('CORS_ORIGINS', function (): void {
    afterEach(fn() => putenv('CORS_ORIGINS'));

    it('sends no CORS headers while unset', function (): void {
        $response = exampleSend(exampleApp(), Requests::make('GET', '/up', ['Origin' => 'https://app.example.com']));

        expect($response->hasHeader('Access-Control-Allow-Origin'))->toBeFalse()
            ->and($response->hasHeader('Vary'))->toBeFalse();
    });

    it('answers the preflight before routing, marks the listed origin and leaves others unmarked, errors included', function (): void {
        putenv('CORS_ORIGINS=https://app.example.com, https://admin.example.com');
        $app = exampleApp();
        $call = static function (string $method, string $uri, string $origin) use ($app): array {
            $headers = ['Origin' => $origin] + ($method === 'OPTIONS' ? ['Access-Control-Request-Method' => 'POST'] : []);
            $response = exampleSend($app, Requests::make($method, $uri, $headers));

            return [$response->getStatusCode(), $response->getHeaderLine('Access-Control-Allow-Origin'), $response->getHeaderLine('Vary')];
        };

        expect($call('OPTIONS', '/nowhere', 'https://app.example.com'))->toBe([204, 'https://app.example.com', 'Origin'])
            ->and($call('OPTIONS', '/nowhere', 'https://evil.example'))->toBe([204, '', 'Origin'])
            ->and($call('GET', '/up', 'https://admin.example.com'))->toBe([200, 'https://admin.example.com', 'Origin'])
            ->and($call('GET', '/up', 'https://evil.example'))->toBe([200, '', 'Origin'])
            ->and($call('GET', '/missing', 'https://app.example.com'))->toBe([404, 'https://app.example.com', 'Origin']);
    });
});
