<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Routing\Router;
use Plumber\Tests\Support\Fixture\Color;
use Plumber\Tests\Support\Fixture\CountingAction;
use Plumber\Tests\Support\Fixture\Greeter;
use Plumber\Tests\Support\Fixture\GreetingController;
use Plumber\Tests\Support\Fixture\InvokableAction;
use Plumber\Tests\Support\Fixture\Payload;
use Plumber\Tests\Support\Fixture\Trace;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Plumber\Tests\Support\TestStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

function plumberCall(App $app, string $method, string $uri, array $headers = [], ?string $body = null): ResponseInterface
{
    return $app->handle(Requests::make($method, $uri, $headers, $body));
}

describe('handler return values', function (): void {
    it('turns a handler result into a response', function (Closure $handler, int $status, string $type, string $body): void {
        $app = TestApp::make();
        $app->get('/x', $handler);

        $response = plumberCall($app, 'GET', '/x');

        expect($response->getStatusCode())->toBe($status)
            ->and($response->getHeaderLine('Content-Type'))->toBe($type)
            ->and((string) $response->getBody())->toBe($body);
    })->with([
        'string' => [static fn() => 'plain text', 200, 'text/plain; charset=utf-8', 'plain text'],
        'array' => [static fn() => ['a' => 1, 'list' => [1, 2]], 200, 'application/json', '{"a":1,"list":[1,2]}'],
        'JsonSerializable' => [static fn() => new Payload(5), 200, 'application/json', '{"id":5,"kind":"payload"}'],
        'null is 204' => [static fn() => null, 204, '', ''],
        'Stringable' => [static fn() => new class implements Stringable {
            public function __toString(): string
            {
                return 'stringy';
            }
        }, 200, 'text/plain; charset=utf-8', 'stringy'],
    ]);

    it('passes a response through, keeping status and headers', function (): void {
        $app = TestApp::make();
        $app->post('/things', static fn(Responder $respond) => $respond->json(['id' => 1], 201, ['Location' => '/things/1']));

        $response = plumberCall($app, 'POST', '/things');

        expect($response->getStatusCode())->toBe(201)
            ->and($response->getHeaderLine('Location'))->toBe('/things/1')
            ->and(Requests::decode($response))->toBe(['id' => 1]);
    });

    it('supports redirects and empty 204s from the responder', function (): void {
        $app = TestApp::make();
        $app->get('/old', static fn(Responder $respond) => $respond->redirect('/new', 301));
        $app->delete('/x', static fn(Responder $respond) => $respond->noContent());

        expect(plumberCall($app, 'GET', '/old')->getStatusCode())->toBe(301)
            ->and(plumberCall($app, 'GET', '/old')->getHeaderLine('Location'))->toBe('/new')
            ->and(plumberCall($app, 'DELETE', '/x')->getStatusCode())->toBe(204);
    });

    it('answers 500 when a handler returns something that is not a response', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => 42);

        $response = plumberCall($app, 'GET', '/x');

        expect($response->getStatusCode())->toBe(500)
            ->and(Requests::decode($response))->toBe(['error' => 'Internal Server Error']);
    });
});

describe('verbs and registration', function (): void {
    it('registers a route per verb helper', function (string $helper, string $method): void {
        $app = TestApp::make();
        $app->{$helper}('/x', static fn() => $method);

        expect((string) plumberCall($app, $method, '/x')->getBody())->toBe($method);
    })->with([
        ['get', 'GET'],
        ['post', 'POST'],
        ['put', 'PUT'],
        ['patch', 'PATCH'],
        ['delete', 'DELETE'],
    ]);

    it('maps several methods to one handler', function (): void {
        $app = TestApp::make();
        $route = $app->map([Method::Get, Method::Post], '/multi', static fn() => 'multi');

        expect($route->methods)->toBe([Method::Get, Method::Post])
            ->and(plumberCall($app, 'GET', '/multi')->getStatusCode())->toBe(200)
            ->and(plumberCall($app, 'POST', '/multi')->getStatusCode())->toBe(200)
            ->and(plumberCall($app, 'PUT', '/multi')->getStatusCode())->toBe(405);
    });

    it('any() answers every method', function (string $method): void {
        $app = TestApp::make();
        $app->any('/any', static fn() => 'any');

        expect(plumberCall($app, $method, '/any')->getStatusCode())->toBe(200);
    })->with(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

    it('prefixes grouped routes, and groups nest', function (): void {
        $app = TestApp::make();
        $app->group('/api', function (Router $r): void {
            $r->get('/ping', static fn() => 'pong');
            $r->group('v1', static function (Router $r): void {
                $r->get('/users', static fn() => 'v1 users');
            });
        });
        $app->get('/outside', static fn() => 'outside');

        expect((string) plumberCall($app, 'GET', '/api/ping')->getBody())->toBe('pong')
            ->and((string) plumberCall($app, 'GET', '/api/v1/users')->getBody())->toBe('v1 users')
            ->and((string) plumberCall($app, 'GET', '/outside')->getBody())->toBe('outside')
            ->and(plumberCall($app, 'GET', '/ping')->getStatusCode())->toBe(404);
    });

    it('serves a static-only app (the route table must not need a parameterised route)', function (): void {
        $app = TestApp::make();
        $app->get('/only', static fn() => 'x');

        expect(plumberCall($app, 'GET', '/only')->getStatusCode())->toBe(200)
            ->and(plumberCall($app, 'GET', '/other')->getStatusCode())->toBe(404)
            ->and(plumberCall($app, 'POST', '/only')->getStatusCode())->toBe(405);
    });
});

describe('route parameters', function (): void {
    it('casts to the handler parameter types', function (): void {
        $app = TestApp::make();
        $app->get('/n/{n}/{f}/{b}', static fn(int $n, float $f, bool $b) => ['n' => $n, 'f' => $f, 'b' => $b]);
        $app->get('/color/{color}', static fn(Color $color) => ['color' => $color->value]);
        $app->get('/s/{name}', static fn(string $name) => $name);

        expect(Requests::decode(plumberCall($app, 'GET', '/n/42/1.5/true')))->toBe(['n' => 42, 'f' => 1.5, 'b' => true])
            ->and(Requests::decode(plumberCall($app, 'GET', '/color/blue')))->toBe(['color' => 'blue'])
            ->and((string) plumberCall($app, 'GET', '/s/ann')->getBody())->toBe('ann');
    });

    it('keeps a parameter whose value is "0"', function (): void {
        $app = TestApp::make();
        $app->get('/users/{id}', static fn(int $id) => ['id' => $id]);
        $app->get('/items/{id}/x', static fn(string $id) => $id);

        expect(Requests::decode(plumberCall($app, 'GET', '/users/0')))->toBe(['id' => 0])
            ->and((string) plumberCall($app, 'GET', '/items/0/x')->getBody())->toBe('0');
    });

    it('answers 404 when a parameter does not fit its type', function (string $uri): void {
        $app = TestApp::make();
        $app->get('/n/{n}', static fn(int $n) => (string) $n);
        $app->get('/color/{color}', static fn(Color $color) => $color->value);

        $response = plumberCall($app, 'GET', $uri);

        expect($response->getStatusCode())->toBe(404)
            ->and(Requests::decode($response))->toBe(['error' => 'Not Found']);
    })->with(['/n/abc', '/n/1.5', '/n/007', '/color/green', '/color/RED']);

    it('answers 404 when the handler type rejects the value, and refuses a route the first one hides', function (): void {
        $app = TestApp::make();
        $app->get('/users/{id}', static fn(int $id) => ['id' => $id]);

        expect(plumberCall($app, 'GET', '/users/abc')->getStatusCode())->toBe(404)
            ->and(Requests::decode(plumberCall($app, 'GET', '/users/7')))->toBe(['id' => 7]);

        $app->get('/users/{name}', static fn(string $name) => ['name' => $name]);

        expect(static fn() => $app->router->compile())->toThrow(LogicException::class, 'GET /users/{name} is never reached');
    });

    it('lets a constraint choose between routes, until the type rejects what the constraint let through', function (): void {
        $app = TestApp::make();
        $app->get('/users/{id:\d+}', static fn(int $id) => ['id' => $id]);
        $app->get('/users/{name}', static fn(string $name) => ['name' => $name]);

        expect(Requests::decode(plumberCall($app, 'GET', '/users/7')))->toBe(['id' => 7])
            ->and(Requests::decode(plumberCall($app, 'GET', '/users/abc')))->toBe(['name' => 'abc'])
            ->and(plumberCall($app, 'GET', '/users/042')->getStatusCode())->toBe(404);
    });

    it('leaves an absent optional parameter to a default or a nullable type', function (): void {
        $app = TestApp::make();
        $app->get('/posts/{slug?}', static fn(?string $slug = null) => ['slug' => $slug]);
        $app->get('/strict/{slug?}', static fn(string $slug) => $slug);

        expect(Requests::decode(plumberCall($app, 'GET', '/posts')))->toBe(['slug' => null])
            ->and(Requests::decode(plumberCall($app, 'GET', '/posts/hello')))->toBe(['slug' => 'hello'])
            ->and((string) plumberCall($app, 'GET', '/strict/hello')->getBody())->toBe('hello')
            ->and(plumberCall($app, 'GET', '/strict')->getStatusCode())->toBe(500);
    });

    it('injects the request, container services and defaults', function (): void {
        $app = TestApp::make();
        $app->get('/inject/{id}', static function (
            ServerRequestInterface $request,
            Greeter $greeter,
            int $id,
            string $suffix = '!',
            ?string $maybe = null,
        ) {
            return [$request->getMethod(), $greeter->greet((string) $id), $suffix, $maybe];
        });

        expect(Requests::decode(plumberCall($app, 'GET', '/inject/3')))->toBe(['GET', 'Hello, 3!', '!', null]);
    });

    it('answers 500 when an argument cannot be resolved', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn(string $unknown) => $unknown);

        expect(plumberCall($app, 'GET', '/x')->getStatusCode())->toBe(500);
    });
});

describe('class handlers and controllers', function (): void {
    it('autowires an invokable class handler', function (): void {
        $app = TestApp::make();
        $app->get('/inv/{id}', InvokableAction::class);

        expect((string) plumberCall($app, 'GET', '/inv/9')->getBody())->toBe('Hello, #9!');
    });

    it('calls [class, method] handlers', function (): void {
        $app = TestApp::make();
        $app->get('/g/{name}', [GreetingController::class, 'greet']);

        expect((string) plumberCall($app, 'GET', '/g/bob')->getBody())->toBe('Hello, bob!');
    });

    it('builds a class handler anew for every request, unless it is registered with set()', function (): void {
        $autowired = TestApp::make();
        $autowired->get('/n', CountingAction::class);
        $bound = TestApp::make();
        $bound->container->set(CountingAction::class, static fn(): CountingAction => new CountingAction());
        $bound->get('/n', CountingAction::class);

        $calls = static fn(App $app): array => [
            Requests::decode(plumberCall($app, 'GET', '/n'))['calls'],
            Requests::decode(plumberCall($app, 'GET', '/n'))['calls'],
        ];

        expect($calls($autowired))->toBe([1, 1])
            ->and($calls($bound))->toBe([1, 2]);
    });

    it('answers 500 for a handler class without the method', function (): void {
        $app = TestApp::make();
        $app->get('/x', [GreetingController::class, 'missing']);

        expect(plumberCall($app, 'GET', '/x')->getStatusCode())->toBe(500);
    });

    it('registers #[Route] controllers with autowired dependencies', function (): void {
        $app = TestApp::make();
        $app->controllers(GreetingController::class);

        expect((string) plumberCall($app, 'GET', '/greet/ann')->getBody())->toBe('Hello, ann!')
            ->and(Requests::decode(plumberCall($app, 'GET', '/color/red')))->toBe(['color' => 'red']);

        $created = plumberCall($app, 'POST', '/greet');
        expect($created->getStatusCode())->toBe(201)
            ->and($created->getHeaderLine('X-Trace'))->toBe('class') // the route-level middleware ran
            ->and($app->router->url('greet', ['name' => 'zed']))->toBe('/greet/zed');
    });

    it('uses a service the container was configured with', function (): void {
        $container = new Container();
        $container->instance(Greeter::class, new class extends Greeter {
            public function greet(string $name): string
            {
                return "Yo {$name}";
            }
        });
        $app = new App($container);
        $app->controllers(GreetingController::class);

        expect((string) plumberCall($app, 'GET', '/greet/al')->getBody())->toBe('Yo al');
    });
});

describe('not found and method not allowed', function (): void {
    it('answers 404 JSON for an unknown path', function (): void {
        $app = TestApp::make();
        $app->get('/known', static fn() => 'x');

        $response = plumberCall($app, 'GET', '/unknown');

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and(Requests::decode($response))->toBe(['error' => 'Not Found']);
    });

    it('answers 405 with an Allow header', function (array $routes, string $method, string $allow): void {
        $app = TestApp::make();
        foreach ($routes as $registered) {
            $app->map($registered, '/res', static fn() => 'x');
        }

        $response = plumberCall($app, $method, '/res');

        expect($response->getStatusCode())->toBe(405)
            ->and($response->getHeaderLine('Allow'))->toBe($allow)
            ->and(Requests::decode($response))->toBe(['error' => 'Method Not Allowed']);
    })->with([
        'GET route implies HEAD' => [[Method::Get], 'POST', 'GET, HEAD'],
        'several methods' => [[Method::Get, Method::Put], 'DELETE', 'GET, HEAD, PUT'],
        'no GET, no HEAD' => [[Method::Post], 'GET', 'POST'],
        'OPTIONS is not answered for you' => [[Method::Get], 'OPTIONS', 'GET, HEAD'],
    ]);

    it('answers 501 for an unknown HTTP method', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => 'x');

        expect(plumberCall($app, 'BREW', '/x')->getStatusCode())->toBe(501);
    });

    it('routes a trailing-slash-less root', function (): void {
        $app = TestApp::make();
        $app->get('/', static fn() => 'home');

        expect((string) plumberCall($app, 'GET', '/')->getBody())->toBe('home');
    });
});

describe('HEAD', function (): void {
    it('is routed like GET but answers without a body, keeping the GET size', function (): void {
        $app = TestApp::make();
        $app->get('/doc', static fn() => ['hello' => 'world']);

        $get = plumberCall($app, 'GET', '/doc');
        $head = plumberCall($app, 'HEAD', '/doc');

        expect($head->getStatusCode())->toBe(200)
            ->and((string) $head->getBody())->toBe('')
            ->and($head->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and($head->getHeaderLine('Content-Length'))->toBe((string) strlen((string) $get->getBody()))
            ->and($get->hasHeader('Content-Length'))->toBeFalse();
    });

    it('keeps the size of a one-byte body', function (): void {
        $app = TestApp::make();
        $app->get('/one', static fn(Responder $respond) => $respond->text('x'));

        expect(plumberCall($app, 'HEAD', '/one')->getHeaderLine('Content-Length'))->toBe('1');
    });

    it('keeps a Content-Length the handler set itself', function (): void {
        $app = TestApp::make();
        $app->get('/doc', static fn(Responder $respond) => $respond->text('abcdef', headers: ['Content-Length' => '999']));

        expect(plumberCall($app, 'HEAD', '/doc')->getHeaderLine('Content-Length'))->toBe('999');
    });

    it('adds no Content-Length for an empty body', function (): void {
        $app = TestApp::make();
        $app->get('/empty', static fn() => null);

        $head = plumberCall($app, 'HEAD', '/empty');

        expect($head->getStatusCode())->toBe(204)
            ->and($head->hasHeader('Content-Length'))->toBeFalse();
    });

    it('adds no Content-Length when the body size is unknown', function (): void {
        $app = TestApp::make();
        $app->get('/stream', static fn() => new HttpFactory()
            ->createResponse(200)
            ->withBody(new TestStream('streamed', seekable: false, sizeKnown: false)));

        $head = plumberCall($app, 'HEAD', '/stream');

        expect($head->getStatusCode())->toBe(200)
            ->and((string) $head->getBody())->toBe('')
            ->and($head->hasHeader('Content-Length'))->toBeFalse();
    });

    it('turns an error answer into a body-less one with its size too', function (): void {
        $app = TestApp::make();
        $app->get('/x', static fn() => 'x');

        $head = plumberCall($app, 'HEAD', '/missing');

        expect($head->getStatusCode())->toBe(404)
            ->and((string) $head->getBody())->toBe('')
            ->and($head->getHeaderLine('Content-Length'))->toBe((string) strlen('{"error":"Not Found"}'));
    });

    it('does not make a GET-less route answer HEAD', function (): void {
        $app = TestApp::make();
        $app->post('/only-post', static fn() => 'x');

        expect(plumberCall($app, 'HEAD', '/only-post')->getStatusCode())->toBe(405);
    });

    it('does not strip the body of other methods', function (): void {
        $app = TestApp::make();
        $app->post('/p', static fn() => 'body');

        expect((string) plumberCall($app, 'POST', '/p')->getBody())->toBe('body');
    });
});
