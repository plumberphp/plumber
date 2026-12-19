<?php

declare(strict_types=1);

namespace Plumber\Tests\Unit\Routing;

use InvalidArgumentException;
use LogicException;
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route as RouteAttribute;
use Plumber\Routing\Error\MethodNotAllowed;
use Plumber\Routing\Error\RouteNotFound;
use Plumber\Routing\Router;
use RuntimeException;

final class UsersController
{
    #[RouteAttribute(Method::Get, '/users', name: 'users.index')]
    public function index(): string
    {
        return 'index';
    }

    #[RouteAttribute(Method::Get, '/users/{id}', name: 'users.show', middleware: ['MwOne', 'MwTwo'])]
    #[RouteAttribute([Method::Put, Method::Patch], '/users/{id}')]
    public function update(): string
    {
        return 'update';
    }

    public function helper(): void {}
}

final class OtherController
{
    #[RouteAttribute(Method::Post, '/other')]
    public function create(): void {}
}

final class UnroutedController
{
    public function hi(): void {}
}

function plumberNewRouter(): Router
{
    return new Router();
}

function plumberRoute(Router $router, Method $method, string $path): mixed
{
    $result = $router->match($method, $path);

    return $result->isOk() ? $result->unwrap() : $result->unwrapErr();
}

describe('registration', function (): void {
    it('registers a route per verb helper', function (string $verb, Method $method): void {
        $router = plumberNewRouter();
        $route = $router->{$verb}('/x', static fn() => null);

        expect($route->methods)->toBe([$method])->and($router->routes)->toContain($route);
    })->with([
        ['get', Method::Get],
        ['post', Method::Post],
        ['put', Method::Put],
        ['patch', Method::Patch],
        ['delete', Method::Delete],
    ]);

    it('registers any() for every method', function (): void {
        $router = new Router();

        expect($router->any('/x', static fn() => null)->methods)->toBe(Method::cases());
    });

    it('map() takes one method or a list', function (): void {
        $router = new Router();

        expect($router->map(Method::Get, '/a', 'H')->methods)->toBe([Method::Get])
            ->and($router->map([Method::Get, Method::Post], '/b', 'H')->methods)->toBe([Method::Get, Method::Post]);
    });

    it('normalizes slashes in paths', function (string $given, string $expected): void {
        expect(new Router()->get($given, static fn() => null)->path)->toBe($expected);
    })->with([
        ['x', '/x'],
        ['/x', '/x'],
        ['/x/', '/x'],
        ['//x//', '/x'],
        ['', '/'],
        ['/', '/'],
        ['a/b', '/a/b'],
    ]);

    it('keeps routes in registration order', function (): void {
        $router = new Router();
        $a = $router->get('/a', static fn() => null);
        $b = $router->post('/b', static fn() => null);

        expect($router->routes)->toBe([$a, $b]);
    });
});

describe('match()', function (): void {
    it('finds a static route', function (): void {
        $router = plumberNewRouter();
        $route = $router->get('/about', static fn() => null);
        $found = plumberRoute($router, Method::Get, '/about');

        expect($found->route)->toBe($route)->and($found->params)->toBe([]);
    });

    it('finds a dynamic route with decoded parameters', function (): void {
        $router = plumberNewRouter();
        $route = $router->get('/users/{id}/posts/{slug}', static fn() => null);
        $found = plumberRoute($router, Method::Get, '/users/7/posts/hello%20world');

        expect($found->route)->toBe($route)->and($found->params)->toBe(['id' => '7', 'slug' => 'hello world']);
    });

    it('keeps a parameter whose value is "0"', function (): void {
        $router = plumberNewRouter();
        $router->get('/users/{id}', static fn() => null);
        $router->get('/files/{name}.{ext}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/users/0')->params)->toBe(['id' => '0'])
            ->and(plumberRoute($router, Method::Get, '/files/0.0')->params)->toBe(['name' => '0', 'ext' => '0']);
    });

    it('binds a required parameter after an unmatched optional one', function (): void {
        $router = plumberNewRouter();
        $router->get('/other/{id}', static fn() => null);
        $router->get('/{a?}/{b}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/x')->params)->toBe(['b' => 'x'])
            ->and(plumberRoute($router, Method::Get, '/1/x')->params)->toBe(['a' => '1', 'b' => 'x']);
    });

    it('picks the route of the method', function (): void {
        $router = plumberNewRouter();
        $get = $router->get('/things/{id}', static fn() => null);
        $post = $router->post('/things/{id}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/things/1')->route)->toBe($get)
            ->and(plumberRoute($router, Method::Post, '/things/1')->route)->toBe($post);
    });

    it('serves HEAD through a GET route, and through a HEAD route registered before it', function (): void {
        $router = plumberNewRouter();
        $get = $router->get('/a/{id}', static fn() => null);

        expect(plumberRoute($router, Method::Head, '/a/1')->route)->toBe($get);

        $router = plumberNewRouter();
        $head = $router->map(Method::Head, '/b/{id}', static fn() => null);
        $get = $router->get('/b/{id}', static fn() => null);

        expect(plumberRoute($router, Method::Head, '/b/1')->route)->toBe($head)
            ->and(plumberRoute($router, Method::Get, '/b/1')->route)->toBe($get);
    });

    it('is a RouteNotFound when no route of any method matches', function (string $method, string $path): void {
        $router = plumberNewRouter();
        $router->get('/users/{id}', static fn() => null);
        $router->post('/exact', static fn() => null);

        $error = plumberRoute($router, Method::from($method), $path);

        expect($error)->toBeInstanceOf(RouteNotFound::class)
            ->and($error->method->value)->toBe($method)
            ->and($error->path)->toBe($path);
    })->with([
        ['GET', '/nothing'],
        ['GET', '/users'],
        ['GET', '/users/1/2'],
        ['POST', '/'],
        ['DELETE', '/exact/extra'],
    ]);

    it('is a MethodNotAllowed listing the other methods that match', function (): void {
        $router = plumberNewRouter();
        $router->get('/a/{id}', static fn() => null);
        $router->put('/a/{id}', static fn() => null);
        $router->delete('/a/{id}', static fn() => null);

        $error = plumberRoute($router, Method::Post, '/a/1');

        expect($error)->toBeInstanceOf(MethodNotAllowed::class)
            ->and($error->method)->toBe(Method::Post)
            ->and($error->path)->toBe('/a/1')
            // Method::cases() order; HEAD is allowed through GET.
            ->and($error->allowed)->toBe([Method::Get, Method::Head, Method::Put, Method::Delete]);
    });

    it('lists only the methods that match the path, not the whole path set', function (): void {
        $router = plumberNewRouter();
        $router->get('/a', static fn() => null);
        $router->post('/b', static fn() => null);

        expect(plumberRoute($router, Method::Delete, '/a')->allowed)->toBe([Method::Get, Method::Head])
            ->and(plumberRoute($router, Method::Delete, '/b')->allowed)->toBe([Method::Post]);
    });

    it('does not list HEAD for a POST-only route, and excludes the requested method', function (): void {
        $router = plumberNewRouter();
        $router->post('/p', static fn() => null);
        $router->any('/all/{x}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/p')->allowed)->toBe([Method::Post])
            ->and(plumberRoute($router, Method::Head, '/p')->allowed)->toBe([Method::Post]);
    });

    it('lets the first registered route win, whatever its kind', function (): void {
        $router = plumberNewRouter();
        $dynamic = $router->get('/users/{id}', static fn() => null);
        $static = $router->get('/users/me', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/users/me')->route)->toBe($dynamic)
            ->and(plumberRoute($router, Method::Get, '/users/me')->params)->toBe(['id' => 'me']);

        $router = plumberNewRouter();
        $static = $router->get('/users/me', static fn() => null);
        $dynamic = $router->get('/users/{id}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/users/me')->route)->toBe($static)
            ->and(plumberRoute($router, Method::Get, '/users/you')->route)->toBe($dynamic);
    });

    it('lets the first registered route win across prefixes', function (): void {
        $router = plumberNewRouter();
        $catchAll = $router->get('/{path:.+}', static fn() => null);
        $router->get('/docs/{page}', static fn() => null);
        $router->get('/docs/intro', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/docs/intro')->route)->toBe($catchAll);

        $router = plumberNewRouter();
        $docs = $router->get('/docs/{page}', static fn() => null);
        $router->get('/{path:.+}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/docs/intro')->route)->toBe($docs);
    });

    it('keeps the order between combined and standalone routes', function (): void {
        $router = plumberNewRouter();
        $standalone = $router->get('/s/{x:(a|b)}', static fn() => null);
        $combined = $router->get('/s/{y}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/s/a')->route)->toBe($standalone)
            ->and(plumberRoute($router, Method::Get, '/s/c')->route)->toBe($combined);

        $router = plumberNewRouter();
        $combined = $router->get('/s/{y}', static fn() => null);
        $router->get('/s/{x:(a|b)}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/s/a')->route)->toBe($combined);
    });

    it('finds a standalone route registered before a lower-priority combined match', function (): void {
        $router = plumberNewRouter();
        $router->get('/s/{x:(a|b)}/z', static fn() => null);
        $second = $router->get('/s/{y}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/s/q')->route)->toBe($second);
    });

    it('matches the root path through routes whose segments are all optional', function (): void {
        $router = plumberNewRouter();
        $router->get('/{page?}', static fn() => 'p');

        expect(plumberRoute($router, Method::Get, '/')->params)->toBe([])
            ->and(plumberRoute($router, Method::Get, '/2')->params)->toBe(['page' => '2']);
    });

    it('matches the root path through a standalone optional route', function (): void {
        $router = plumberNewRouter();
        $router->get('/{page?:(a|b)}', static fn() => 'p');

        expect(plumberRoute($router, Method::Get, '/')->params)->toBe([])
            ->and(plumberRoute($router, Method::Get, '/a')->params)->toBe(['page' => 'a'])
            ->and(plumberRoute($router, Method::Get, '/c'))->toBeInstanceOf(RouteNotFound::class);
    });

    it('keeps registration order between an optional-only route and one that matches / directly', function (): void {
        $router = plumberNewRouter();
        $optional = $router->get('/{page?}', static fn() => null);
        $router->get('/{rest:.*}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/')->route)->toBe($optional)
            ->and(plumberRoute($router, Method::Get, '/x')->route)->toBe($optional);

        $router = plumberNewRouter();
        $wildcard = $router->get('/{rest:.*}', static fn() => null);
        $router->get('/{page?}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/')->route)->toBe($wildcard);
    });

    it('prefers a static / over a dynamic root route registered later', function (): void {
        $router = plumberNewRouter();
        $home = $router->get('/', static fn() => null);
        $router->get('/{page?}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/')->route)->toBe($home);
    });

    it('handles more routes in one prefix than fit one combined regex', function (): void {
        $router = plumberNewRouter();
        $routes = [];
        for ($i = 0; $i < 150; $i++) {
            // one literal prefix ("many"), so the routes share a partition and fill three chunks
            $routes[$i] = $router->get("/many/{v:v{$i}}", static fn() => null);
        }

        expect(plumberRoute($router, Method::Get, '/many/v0')->route)->toBe($routes[0])
            ->and(plumberRoute($router, Method::Get, '/many/v63')->route)->toBe($routes[63])
            ->and(plumberRoute($router, Method::Get, '/many/v64')->route)->toBe($routes[64])
            ->and(plumberRoute($router, Method::Get, '/many/v100')->route)->toBe($routes[100])
            ->and(plumberRoute($router, Method::Get, '/many/v149')->params)->toBe(['v' => 'v149'])
            ->and(plumberRoute($router, Method::Get, '/many/v150'))->toBeInstanceOf(RouteNotFound::class);
    });

    it('bounds a combined match by an earlier static route and vice versa', function (): void {
        $router = plumberNewRouter();
        $first = $router->get('/q/{n:\d+}', static fn() => null);
        $static = $router->get('/q/5', static fn() => null);
        $last = $router->get('/q/{any}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/q/5')->route)->toBe($first)
            ->and(plumberRoute($router, Method::Get, '/q/x')->route)->toBe($last);

        $router = plumberNewRouter();
        $static = $router->get('/q/x', static fn() => null);
        $router->get('/q/{any}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/q/x')->route)->toBe($static);
    });

    it('keeps an earlier static route ahead of a later dynamic one behind a non-matching dynamic route', function (): void {
        $router = plumberNewRouter();
        $router->get('/q/{n:\d+}', static fn() => null);
        $static = $router->get('/q/x', static fn() => null);
        $router->get('/q/{any}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/q/x')->route)->toBe($static);
    });

    it('bounds a later chunk by an earlier match', function (): void {
        $router = plumberNewRouter();
        $static = $router->get('/b/x', static fn() => null);
        for ($i = 0; $i < 70; $i++) {
            $router->get("/b/{v:p{$i}}", static fn() => null);
        }
        $router->get('/b/{any}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/b/x')->route)->toBe($static)
            ->and(plumberRoute($router, Method::Get, '/b/p69')->params)->toBe(['v' => 'p69']);
    });

    it('rebuilds its matcher after a route is registered', function (): void {
        $router = plumberNewRouter();
        expect(plumberRoute($router, Method::Get, '/late'))->toBeInstanceOf(RouteNotFound::class);

        $late = $router->get('/late', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/late')->route)->toBe($late);
    });

    it('routes an optional parameter with a short literal prefix, present or absent', function (string $pattern, string $path, array $params): void {
        $router = plumberNewRouter();
        $route = $router->get($pattern, static fn() => null);

        $match = plumberRoute($router, Method::Get, $path);

        expect($match->route)->toBe($route)->and($match->params)->toBe($params);
    })->with([
        'one-character prefix, absent' => ['/a/{x?}', '/a', []],
        'one-character prefix, given' => ['/a/{x?}', '/a/b', ['x' => 'b']],
        'two one-character segments, absent' => ['/a/b/{x?}', '/a/b', []],
        'two one-character segments, given' => ['/a/b/{x?}', '/a/b/c', ['x' => 'c']],
        'long prefix, absent' => ['/posts/{slug?}', '/posts', []],
    ]);

    it('matches deep static-prefix routes', function (): void {
        $router = plumberNewRouter();
        $deep = $router->get('/api/v1/users/{id}', static fn() => null);
        $optional = $router->get('/api/v1/tags/{tag?}', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/api/v1/users/9')->route)->toBe($deep)
            ->and(plumberRoute($router, Method::Get, '/api/v1/tags')->route)->toBe($optional)
            ->and(plumberRoute($router, Method::Get, '/api/v1/tags/x')->params)->toBe(['tag' => 'x'])
            ->and(plumberRoute($router, Method::Get, '/api/v1'))->toBeInstanceOf(RouteNotFound::class)
            ->and(plumberRoute($router, Method::Get, '/api/v1/users/'))->toBeInstanceOf(RouteNotFound::class);
    });

    it('does not warn on a constraint with a control verb (no shared alternation)', function (string $constraint, string $captured): void {
        $router = plumberNewRouter();
        $verb = $router->get("/v/{x:{$constraint}}", static fn() => null);
        $plain = $router->get('/v/{y}/tail', static fn() => null);

        expect(plumberRoute($router, Method::Get, '/v/ab')->route)->toBe($verb)
            ->and(plumberRoute($router, Method::Get, '/v/ab')->params)->toBe(['x' => $captured])
            ->and(plumberRoute($router, Method::Get, '/v/q/tail')->route)->toBe($plain)
            ->and(plumberRoute($router, Method::Get, '/v/zz'))->toBeInstanceOf(RouteNotFound::class);
        expect($verb->compiled->pattern)->toBeNull();
    })->with([
        // (*ACCEPT) ends the whole match at once, inside the group.
        'ACCEPT' => ['a(*ACCEPT)b', 'a'],
        'MARK' => ['a(*MARK:x)b', 'ab'],
    ]);

    it('fails loudly, never as a 404, on a pathological split', function (): void {
        $router = plumberNewRouter();
        $router->get('/{a:[a-z-]+}-{b:[a-z-]+}', static fn() => null);

        expect(static fn() => $router->match(Method::Get, '/' . str_repeat('-', 20_000) . 'x/'))
            ->toThrow(RuntimeException::class, 'Route matching failed');
    });
});

describe('group()', function (): void {
    it('prefixes routes and nests', function (): void {
        $router = new Router();
        $router->group('/api', static function (Router $router): void {
            $router->get('/ping', static fn() => null);
            $router->group('v1/', static function (Router $router): void {
                $router->get('/users', static fn() => null);
            });
            $router->get('/after', static fn() => null);
        });
        $router->get('/outside', static fn() => null);

        expect(array_map(static fn($route) => $route->path, $router->routes))
            ->toBe(['/api/ping', '/api/v1/users', '/api/after', '/outside']);
    });

    it('adds no segment for an empty or "/" prefix, so a nested middleware-only group keeps its URLs', function (): void {
        $router = new Router();
        $router->group('/a', static function (Router $router): void {
            $router->group('', static function (Router $router): void {
                $router->get('/b', static fn() => null);
            }, ['auth']);
            $router->group('/', static function (Router $router): void {
                $router->get('/c', static fn() => null);
                $router->group('//', static function (Router $router): void {
                    $router->get('/', static fn() => null);
                });
            });
        });
        $router->group('', static function (Router $router): void {
            $router->get('/d', static fn() => null);
        });

        expect(array_map(static fn($route) => $route->path, $router->routes))
            ->toBe(['/a/b', '/a/c', '/a', '/d'])
            ->and($router->routes[0]->middleware)->toBe(['auth'])
            ->and($router->match(Method::Get, '/a/b')->isOk())->toBeTrue();
    });

    it('passes the router to the closure', function (): void {
        $router = new Router();
        $seen = null;
        $router->group('/x', static function (Router $r) use (&$seen): void {
            $seen = $r;
        });

        expect($seen)->toBe($router);
    });

    it('gives routes the group middleware, accumulating over nested groups', function (): void {
        $router = new Router();
        $router->group('/a', static function (Router $router): void {
            $router->get('/one', static fn() => null);
            $router->group('/b', static function (Router $router): void {
                $router->get('/two', static fn() => null)->middleware('route');
            }, ['inner']);
        }, ['outer']);
        $router->get('/three', static fn() => null);

        expect($router->routes[0]->middleware)->toBe(['outer'])
            ->and($router->routes[1]->middleware)->toBe(['outer', 'inner', 'route'])
            ->and($router->routes[2]->middleware)->toBe([]);
    });

    it('restores the prefix and middleware after an exception in the closure', function (): void {
        $router = new Router();

        expect(static fn() => $router->group('/broken', static function (Router $router): void {
            $router->group('/inner', static function (): void {
                throw new RuntimeException('nope');
            }, ['mw-inner']);
        }, ['mw-outer']))->toThrow(RuntimeException::class, 'nope');

        $route = $router->get('/clean', static fn() => null);

        expect($route->path)->toBe('/clean')->and($route->middleware)->toBe([]);
    });
});

describe('controllers()', function (): void {
    it('registers the #[Route] methods, repeatable, with name and middleware', function (): void {
        $router = new Router();
        $router->controllers(UsersController::class, OtherController::class);

        $routes = $router->routes;

        expect($routes)->toHaveCount(4)
            ->and($routes[0]->path)->toBe('/users')
            ->and($routes[0]->methods)->toBe([Method::Get])
            ->and($routes[0]->handler)->toBe([UsersController::class, 'index'])
            ->and($routes[0]->name)->toBe('users.index')
            ->and($routes[1]->path)->toBe('/users/{id}')
            ->and($routes[1]->handler)->toBe([UsersController::class, 'update'])
            ->and($routes[1]->name)->toBe('users.show')
            ->and($routes[1]->middleware)->toBe(['MwOne', 'MwTwo'])
            ->and($routes[2]->methods)->toBe([Method::Put, Method::Patch])
            ->and($routes[2]->name)->toBeNull()
            ->and($routes[2]->middleware)->toBe([])
            ->and($routes[3]->handler)->toBe([OtherController::class, 'create']);
    });

    it('honours an enclosing group', function (): void {
        $router = new Router();
        $router->group('/admin', static fn(Router $r) => $r->controllers(OtherController::class), ['guard']);

        expect($router->routes[0]->path)->toBe('/admin/other')
            ->and($router->routes[0]->middleware)->toBe(['guard']);
    });

    it('rejects a controller that registers no route', function (string $controller): void {
        $router = new Router();

        expect(static fn() => $router->controllers(OtherController::class, $controller))->toThrow(
            LogicException::class,
            "{$controller} has no #[Plumber\\Routing\\Attribute\\Route] method.",
        );
    })->with([
        'no attributes' => [UnroutedController::class],
    ]);

    it('registers nothing for no controllers', function (): void {
        $router = new Router();
        $router->controllers();

        expect($router->routes)->toBe([]);
    });

    it('builds the attribute with a single method or a list', function (): void {
        expect(new RouteAttribute(Method::Get, '/x')->methods)->toBe([Method::Get])
            ->and(new RouteAttribute([Method::Get, Method::Post], '/x')->methods)->toBe([Method::Get, Method::Post])
            ->and(new RouteAttribute(Method::Get, '/x')->name)->toBeNull()
            ->and(new RouteAttribute(Method::Get, '/x')->middleware)->toBe([]);
    });
});

describe('url()', function (): void {
    it('builds the URL of a named route', function (): void {
        $router = new Router();
        $router->get('/users/{id}/posts/{slug?}', static fn() => null)->name('post');

        expect($router->url('post', ['id' => 3]))->toBe('/users/3/posts')
            ->and($router->url('post', ['id' => 3, 'slug' => 'a b']))->toBe('/users/3/posts/a%20b')
            ->and($router->url('post', ['id' => 3, 'page' => 2]))->toBe('/users/3/posts?page=2');
    });

    it('uses the first route of a name', function (): void {
        $router = new Router();
        $router->get('/first', static fn() => null)->name('n');
        $router->get('/second', static fn() => null)->name('n');

        expect($router->url('n'))->toBe('/first');
    });

    it('rejects an unknown name', function (): void {
        $router = new Router();
        $router->get('/x', static fn() => null);

        expect(static fn() => $router->url('nope'))->toThrow(InvalidArgumentException::class, 'No route is named nope.');
    });

    it('rejects missing and empty required parameters', function (): void {
        $router = new Router();
        $router->get('/users/{id}', static fn() => null)->name('user');

        expect(static fn() => $router->url('user'))->toThrow(InvalidArgumentException::class, 'Missing route parameter id.')
            ->and(static fn() => $router->url('user', ['id' => '']))->toThrow(InvalidArgumentException::class, 'must not be empty');
    });
});

describe('compile()', function (): void {
    it('rejects a route that repeats the method and path pattern of an earlier one', function (
        string $first,
        string $second,
        string $message,
    ): void {
        $router = plumberNewRouter();
        $router->get($first, static fn() => null);
        $router->get($second, static fn() => null);

        expect(static fn() => $router->compile())->toThrow(LogicException::class, $message);
    })->with([
        'the same path' => ['/users/{id}', '/users/{id}', 'GET /users/{id} is never reached: GET /users/{id}, registered before it'],
        'another parameter name' => ['/users/{id}', '/users/{uid}', 'GET /users/{uid} is never reached: GET /users/{id}'],
        'a static path, normalized' => ['/about', '/about/', 'GET /about is never reached: GET /about'],
    ]);

    it('rejects a route that an earlier one hides for one of its methods', function (): void {
        $router = plumberNewRouter();
        $router->any('/hook', static fn() => null);
        $router->post('/hook', static fn() => null);

        expect(static fn() => $router->compile())->toThrow(
            LogicException::class,
            'POST /hook is never reached: GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS /hook',
        );
    });

    it('rejects a HEAD route behind a GET route, which answers HEAD too', function (): void {
        $router = plumberNewRouter();
        $router->get('/a/{id}', static fn() => null);
        $router->map(Method::Head, '/a/{id}', static fn() => null);

        expect(static fn() => $router->compile())->toThrow(LogicException::class, 'HEAD /a/{id} is never reached: GET /a/{id}');
    });

    it('names the earlier route that hides it on a pattern that already has several', function (
        Method $method,
        string $message,
    ): void {
        $router = plumberNewRouter();
        $router->get('/items/{id}', static fn() => null);
        $router->post('/items/{id}', static fn() => null);
        $router->map($method, '/items/{key}', static fn() => null);

        expect(static fn() => $router->compile())->toThrow(LogicException::class, $message);
    })->with([
        'POST, behind the second' => [Method::Post, 'POST /items/{key} is never reached: POST /items/{id}'],
        'HEAD, behind the first, as GET answers HEAD' => [Method::Head, 'HEAD /items/{key} is never reached: GET /items/{id}'],
    ]);

    it('accepts overlapping routes that differ in method or pattern', function (): void {
        $router = plumberNewRouter();
        $router->get('/users/me', static fn() => null);
        $router->get('/users/{id:\\d+}', static fn() => null);
        $router->get('/users/{name}', static fn() => null);
        $router->post('/users/{name}', static fn() => null);

        $router->compile();

        expect(plumberRoute($router, Method::Get, '/users/me')->route->path)->toBe('/users/me');
    });

    it('rejects two routes with the same name', function (): void {
        $router = plumberNewRouter();
        $router->get('/users/{id}', static fn() => null)->name('user');
        $router->get('/people/{id}', static fn() => null)->name('user');

        expect(static fn() => $router->compile())->toThrow(
            LogicException::class,
            'Two routes are named "user" (/users/{id} and /people/{id})',
        );
    });

    it('checks again after a route is added, and on the first match without compile()', function (): void {
        $router = plumberNewRouter();
        $router->get('/a', static fn() => null);
        $router->compile();
        $router->get('/a', static fn() => null);

        expect(static fn() => $router->compile())
            ->toThrow(LogicException::class)
            ->and(static fn() => $router->match(Method::Get, '/a'))
            ->toThrow(LogicException::class);
    });
});
