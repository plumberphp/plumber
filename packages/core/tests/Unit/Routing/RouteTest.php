<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Internal\PathCompiler;
use NandorDudas\Plumber\Routing\Route;

function routeFor(string $path, Method|array $methods = Method::Get): Route
{
    return new Route(is_array($methods) ? $methods : [$methods], $path, static fn() => null);
}

describe('Route', function (): void {
    it('exposes what it was built with', function (): void {
        $handler = static fn() => 1;
        $route = new Route([Method::Get, Method::Post], '/x', $handler, ['mw']);

        expect($route->methods)->toBe([Method::Get, Method::Post])
            ->and($route->path)->toBe('/x')
            ->and($route->handler)->toBe($handler)
            ->and($route->middleware)->toBe(['mw'])
            ->and($route->name)->toBeNull();
    });

    it('names itself fluently', function (): void {
        $route = routeFor('/x');

        expect($route->name('home'))->toBe($route)->and($route->name)->toBe('home');
    });

    it('accumulates middleware after the ones it was built with', function (): void {
        $closure = static fn() => null;
        $route = new Route([Method::Get], '/x', static fn() => null, ['group']);

        expect($route->middleware('a', $closure))->toBe($route)
            ->and($route->middleware('b'))->toBe($route)
            ->and($route->middleware)->toBe(['group', 'a', $closure, 'b']);
    });

    describe('allows()', function (): void {
        it('follows the registered methods', function (Method $registered, Method $requested, bool $allowed): void {
            expect(routeFor('/x', $registered)->allows($requested))->toBe($allowed);
        })->with([
            'same' => [Method::Post, Method::Post, true],
            'other' => [Method::Post, Method::Get, false],
            'HEAD through GET' => [Method::Get, Method::Head, true],
            'GET not through HEAD' => [Method::Head, Method::Get, false],
            'explicit HEAD' => [Method::Head, Method::Head, true],
            'no HEAD through POST' => [Method::Post, Method::Head, false],
            'OPTIONS' => [Method::Options, Method::Options, true],
        ]);

        it('accepts any of several methods', function (): void {
            $route = routeFor('/x', [Method::Put, Method::Patch]);

            expect($route->allows(Method::Put))->toBeTrue()
                ->and($route->allows(Method::Patch))->toBeTrue()
                ->and($route->allows(Method::Delete))->toBeFalse();
        });
    });

    describe('matches()', function (): void {
        it('matches paths and extracts decoded parameters', function (string $pattern, string $path, ?array $expected): void {
            expect(routeFor($pattern)->matches($path))->toBe($expected);
        })->with([
            'static' => ['/about', '/about', []],
            'static miss' => ['/about', '/other', null],
            'root' => ['/', '/', []],
            'parameter' => ['/users/{id}', '/users/42', ['id' => '42']],
            'parameter is one segment' => ['/users/{id}', '/users/4/2', null],
            'parameter is not empty' => ['/users/{id}', '/users/', null],
            'two parameters' => ['/{a}/{b}', '/x/y', ['a' => 'x', 'b' => 'y']],
            'decoded' => ['/users/{name}', '/users/J%C3%B3zsef%20B', ['name' => 'József B']],
            'constraint' => ['/users/{id:\d+}', '/users/42', ['id' => '42']],
            'constraint miss' => ['/users/{id:\d+}', '/users/abc', null],
            'constraint with braces' => ['/y/{year:\d{4}}', '/y/2024', ['year' => '2024']],
            'constraint with braces miss' => ['/y/{year:\d{4}}', '/y/202', null],
            'alternation constraint' => ['/{kind:a|b}', '/b', ['kind' => 'b']],
            'catch-all' => ['/files/{path:.+}', '/files/a/b/c.txt', ['path' => 'a/b/c.txt']],
            'catch-all needs something' => ['/files/{path:.+}', '/files/', null],
            'optional present' => ['/posts/{slug?}', '/posts/hello', ['slug' => 'hello']],
            'optional absent' => ['/posts/{slug?}', '/posts', []],
            'optional with constraint' => ['/archive/{year?:\d{4}}', '/archive/1999', ['year' => '1999']],
            'optional with constraint, absent' => ['/archive/{year?:\d{4}}', '/archive', []],
            'optional with constraint, miss' => ['/archive/{year?:\d{4}}', '/archive/99', null],
            'only optional, root' => ['/{page?}', '/', []],
            'only optional, present' => ['/{page?}', '/2', ['page' => '2']],
            'two optional, root' => ['/{a?}/{b?}', '/', []],
            'mixed segment' => ['/file-{id}.txt', '/file-9.txt', ['id' => '9']],
            'regex characters in literals are literal' => ['/a.b+c', '/a.b+c', []],
            'regex characters in literals do not wildcard' => ['/a.b', '/axb', null],
            'case sensitive' => ['/About', '/about', null],
            'trailing slash is another path' => ['/about', '/about/', null],
            'underscore and digits in names' => ['/{user_id1}', '/7', ['user_id1' => '7']],
        ]);

        it('treats a trailing newline as a different path', function (): void {
            expect(routeFor('/about')->matches("/about\n"))->toBeNull();
        });

        it('fails loudly, not with null, on a PCRE error', function (): void {
            $route = routeFor('/{a:(?:a|aa)+}b');

            expect(static fn() => $route->matches('/' . str_repeat('a', 40) . 'bc'))
                ->toThrow(RuntimeException::class, 'Route matching failed');
        });
    });

    describe('invalid patterns', function (): void {
        it('rejects a duplicate parameter', function (): void {
            expect(static fn() => routeFor('/{a}/{a}'))
                ->toThrow(InvalidArgumentException::class, 'Invalid route pattern /{a}/{a}: duplicate parameter a.');
        });

        it('rejects a broken constraint at registration', function (): void {
            // PathCompiler probes the constraint with a silenced preg_match(); PHPUnit still reports that warning.
            set_error_handler(static fn(): bool => true);

            try {
                expect(static fn() => routeFor('/{a:(}'))->toThrow(InvalidArgumentException::class, 'Invalid route pattern');
                expect(static fn() => routeFor('/{a:[}'))->toThrow(InvalidArgumentException::class, 'Invalid route pattern');
            } finally {
                restore_error_handler();
            }
        });
    });

    describe('url()', function (): void {
        it('builds a static path', function (): void {
            expect(routeFor('/about')->url())->toBe('/about');
        });

        it('fills parameters, encoding them', function (string $pattern, array $params, string $expected): void {
            expect(routeFor($pattern)->url($params))->toBe($expected);
        })->with([
            'one' => ['/users/{id}', ['id' => 42], '/users/42'],
            'string' => ['/users/{id}', ['id' => 'abc'], '/users/abc'],
            'encoded' => ['/users/{name}', ['name' => 'a b/c'], '/users/a%20b%2Fc'],
            'unicode' => ['/users/{name}', ['name' => 'é'], '/users/%C3%A9'],
            'two' => ['/{a}/{b}', ['a' => 'x', 'b' => 'y'], '/x/y'],
            'float' => ['/p/{n}', ['n' => 1.5], '/p/1.5'],
            'bool' => ['/p/{n}', ['n' => true], '/p/1'],
            'mixed segment' => ['/file-{id}.txt', ['id' => 9], '/file-9.txt'],
            'catch-all keeps slashes' => ['/files/{path:.+}', ['path' => 'a b/c/d'], '/files/a%20b/c/d'],
            'constraint' => ['/users/{id:\d+}', ['id' => 7], '/users/7'],
            'optional omitted' => ['/posts/{slug?}', [], '/posts'],
            'optional given' => ['/posts/{slug?}', ['slug' => 'x'], '/posts/x'],
            'optional empty' => ['/posts/{slug?}', ['slug' => ''], '/posts/'],
            'only optional omitted gives the root' => ['/{page?}', [], '/'],
            'optional in the middle omitted' => ['/a/{b?}/c', [], '/a/c'],
        ]);

        it('turns unknown parameters into the query string', function (): void {
            $route = routeFor('/users/{id}');

            expect($route->url(['id' => 1, 'page' => 2]))->toBe('/users/1?page=2')
                ->and($route->url(['id' => 1, 'q' => 'a b', 'tags' => ['x', 'y']]))->toBe('/users/1?q=a%20b&tags%5B0%5D=x&tags%5B1%5D=y')
                ->and(routeFor('/search')->url(['q' => 'x']))->toBe('/search?q=x')
                ->and(routeFor('/{page?}')->url(['q' => 'x']))->toBe('/?q=x');
        });

        it('uses Stringable values', function (): void {
            $value = new class implements Stringable {
                public function __toString(): string
                {
                    return 'str';
                }
            };

            expect(routeFor('/x/{v}')->url(['v' => $value]))->toBe('/x/str');
        });

        it('rejects a missing required parameter', function (): void {
            expect(static fn() => routeFor('/users/{id}')->url())
                ->toThrow(InvalidArgumentException::class, 'Missing route parameter id.');
        });

        it('rejects an empty required parameter', function (): void {
            expect(static fn() => routeFor('/users/{id}')->url(['id' => '']))
                ->toThrow(InvalidArgumentException::class, 'Route parameter id must not be empty.');
        });
    });
});

describe('PathCompiler', function (): void {
    it('lists placeholders with their position', function (): void {
        $placeholders = PathCompiler::placeholders('/a/{id:\d{2}}/b/{x?}');

        expect($placeholders)->toHaveCount(2)
            ->and($placeholders[0])->toBe(['start' => 2, 'length' => 11, 'slash' => '/', 'name' => 'id', 'pattern' => '\d{2}', 'optional' => false])
            ->and($placeholders[1]['optional'])->toBeTrue()
            ->and($placeholders[1]['pattern'])->toBeNull()
            ->and(PathCompiler::placeholders('/static'))->toBe([]);
    });

    it('lists the parameters in path order and knows static paths', function (): void {
        expect(PathCompiler::compile('/a/{x}/b/{y}')->parameters)->toBe(['x', 'y'])
            ->and(PathCompiler::compile('/a/b')->isStatic())->toBeTrue()
            ->and(PathCompiler::compile('/a/{b}')->isStatic())->toBeFalse();
    });

    it('anchors the regex and rejects a trailing newline', function (): void {
        $groups = [];

        expect(PathCompiler::match(PathCompiler::compile('/a')->regex, '/a', $groups))->toBeTrue()
            ->and(PathCompiler::match(PathCompiler::compile('/a')->regex, "/a\n", $groups))->toBeFalse();
    });

    it('does not combine a constraint with groups or control verbs', function (string $pattern, bool $combinable): void {
        expect(PathCompiler::compile($pattern)->pattern !== null)->toBe($combinable);
    })->with([
        'default' => ['/{a}', true],
        'plain constraint' => ['/{a:\d+}', true],
        'non-capturing group' => ['/{a:(?:x|y)}', true],
        'capturing group' => ['/{a:(x|y)}', false],
        'named group' => ['/{a:(?<n>x)}', false],
        'ACCEPT verb' => ['/{a:x(*ACCEPT)y}', false],
        'MARK verb' => ['/{a:x(*MARK:m)}', false],
        'verb in a later placeholder' => ['/{a}/{b:x(*MARK:m)}', false],
        'group in a later placeholder' => ['/{a}/{b:(x)}', false],
    ]);

    it('returns positional values from a combined match, skipping unmatched optionals', function (): void {
        $compiled = PathCompiler::compile('/a/{x}/{y?}');
        $groups = [];
        preg_match("\x01^(?|{$compiled->pattern})$\x01D", '/a/1', $groups, PREG_UNMATCHED_AS_NULL);

        expect($compiled->positionalValues($groups))->toBe(['x' => '1']);
    });
});
