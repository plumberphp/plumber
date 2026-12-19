<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Internal\PathCompiler;
use Plumber\Routing\RouteDefinition;

function plumberRouteFor(string $path, Method|array $methods = Method::Get): RouteDefinition
{
    return new RouteDefinition(is_array($methods) ? $methods : [$methods], $path, static fn() => null);
}

describe('RouteDefinition', function (): void {
    it('compiles a static route only when its regex is asked for', function (): void {
        $route = plumberRouteFor('/about');
        $raw = new ReflectionProperty(RouteDefinition::class, 'compiledPath');

        expect($route->isStatic)->toBeTrue()
            ->and($raw->getRawValue($route))->toBeNull()
            ->and($route->matches('/about'))->toBe([])
            ->and($raw->getRawValue($route))->not->toBeNull()
            ->and(plumberRouteFor('/users/{id}')->isStatic)->toBeFalse();
    });

    it('exposes what it was built with', function (): void {
        $handler = static fn() => 1;
        $route = new RouteDefinition([Method::Get, Method::Post], '/x', $handler, ['mw']);

        expect($route->methods)->toBe([Method::Get, Method::Post])
            ->and($route->path)->toBe('/x')
            ->and($route->handler)->toBe($handler)
            ->and($route->middleware)->toBe(['mw'])
            ->and($route->name)->toBeNull();
    });

    it('names itself fluently', function (): void {
        $route = plumberRouteFor('/x');

        expect($route->name('home'))->toBe($route)->and($route->name)->toBe('home');
    });

    it('accumulates middleware after the ones it was built with', function (): void {
        $closure = static fn() => null;
        $route = new RouteDefinition([Method::Get], '/x', static fn() => null, ['group']);

        expect($route->middleware('a', $closure))->toBe($route)
            ->and($route->middleware('b'))->toBe($route)
            ->and($route->middleware)->toBe(['group', 'a', $closure, 'b']);
    });

    describe('allows()', function (): void {
        it('follows the registered methods', function (Method $registered, Method $requested, bool $allowed): void {
            expect(plumberRouteFor('/x', $registered)->allows($requested))->toBe($allowed);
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
            $route = plumberRouteFor('/x', [Method::Put, Method::Patch]);

            expect($route->allows(Method::Put))->toBeTrue()
                ->and($route->allows(Method::Patch))->toBeTrue()
                ->and($route->allows(Method::Delete))->toBeFalse();
        });
    });

    describe('matches()', function (): void {
        it('matches paths and extracts decoded parameters', function (string $pattern, string $path, ?array $expected): void {
            expect(plumberRouteFor($pattern)->matches($path))->toBe($expected);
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
            'optional before required, absent' => ['/{a?}/{b}', '/x', ['b' => 'x']],
            'optional before required, present' => ['/{a?}/{b}', '/1/x', ['a' => '1', 'b' => 'x']],
            'optional before two required, absent' => ['/{a?}/{b}/{c}', '/1/x', ['b' => '1', 'c' => 'x']],
            'zero is a value' => ['/users/{id}', '/users/0', ['id' => '0']],
            'zero is a value, in a constrained group' => ['/s/{id:(\d+)}', '/s/0', ['id' => '0']],
            'zero is a value, in a split segment' => ['/f/{name}.{ext}', '/f/0.0', ['name' => '0', 'ext' => '0']],
            'zero is a value, optional' => ['/posts/{slug?}', '/posts/0', ['slug' => '0']],
            'mixed segment' => ['/file-{id}.txt', '/file-9.txt', ['id' => '9']],
            'regex characters in literals are literal' => ['/a.b+c', '/a.b+c', []],
            'regex characters in literals do not wildcard' => ['/a.b', '/axb', null],
            'case sensitive' => ['/About', '/about', null],
            'trailing slash is another path' => ['/about', '/about/', null],
            'underscore and digits in names' => ['/{user_id1}', '/7', ['user_id1' => '7']],
        ]);

        it('treats a trailing newline as a different path', function (): void {
            expect(plumberRouteFor('/about')->matches("/about\n"))->toBeNull();
        });

        it('fails loudly, not with null, on a PCRE error', function (): void {
            $route = plumberRouteFor('/{a:(?:a|aa)+}b');

            expect(static fn() => $route->matches('/' . str_repeat('a', 40) . 'bc'))
                ->toThrow(RuntimeException::class, 'Route matching failed');
        });
    });

    describe('invalid patterns', function (): void {
        it('rejects a duplicate parameter', function (): void {
            expect(static fn() => plumberRouteFor('/{a}/{a}'))
                ->toThrow(InvalidArgumentException::class, 'Invalid route pattern /{a}/{a}: duplicate parameter a.');
        });

        it('rejects a broken constraint at registration, saying what PCRE found wrong', function (string $path, string $reason): void {
            error_clear_last();

            expect(static fn() => plumberRouteFor($path))
                ->toThrow(InvalidArgumentException::class, "Invalid route pattern {$path}: {$reason}")
                ->and(error_get_last())->toBeNull(); // PCRE's own warning is swallowed, not leaked
        })->with([
            'class' => ['/{a:[}', 'missing terminating ] for character class'],
            'group' => ['/{a:(}', 'missing closing parenthesis'],
            'closing' => ['/{a:\\d+)}', 'unmatched closing parenthesis'],
        ]);

        it('names the PCRE error when it cannot even read the placeholders', function (): void {
            $path = '/{a:' . str_repeat('x', 100) . '}';
            $limit = ini_set('pcre.backtrack_limit', '5');

            try {
                expect(static fn() => plumberRouteFor($path))
                    ->toThrow(InvalidArgumentException::class, "Invalid route pattern {$path}: Backtrack limit exhausted");
            } finally {
                ini_set('pcre.backtrack_limit', (string) $limit);
            }
        });

        it('names the PCRE error when it cannot count the groups of a constraint', function (): void {
            // A recursion PCRE refuses at match time, without a warning at compile time. Which error it names depends
            // on the PCRE build ("Internal error", or "JIT stack limit exhausted" where the JIT is on): ask PCRE.
            $delimiter = PathCompiler::DELIMITER;
            expect(preg_match("{$delimiter}(?:x|(?R))|{$delimiter}", subject: ''))->toBeFalse();
            $reason = preg_last_error_msg();

            expect(static fn() => plumberRouteFor('/{a:x|(?R)}'))
                ->toThrow(InvalidArgumentException::class, "Invalid route pattern /{a:x|(?R)}: {$reason}");
        });

        it('rejects a parameter name PCRE cannot use as a group name', function (string $path, string $name): void {
            expect(static fn() => plumberRouteFor($path))
                ->toThrow(InvalidArgumentException::class, "Invalid route pattern {$path}: invalid parameter name {$name}.");
        })->with([
            'digit first, with a group in the constraint' => ['/y/{1a:(a|b)}', '1a'],
            'digit first' => ['/x/{1a}', '1a'],
            'digits only' => ['/x/{1}', '1'],
            'optional' => ['/x/{1a?}', '1a'],
            'nested brace read as a placeholder' => ['/x/{id:\\d{2}', '2'],
        ]);

        it('keeps a name starting with a letter or an underscore', function (string $path, string $name): void {
            expect(plumberRouteFor($path)->compiled->parameters)->toBe([$name]);
        })->with([
            'letter' => ['/x/{a1}', 'a1'],
            'underscore' => ['/x/{_a}', '_a'],
            'upper case' => ['/x/{UserId:(a|b)}', 'UserId'],
        ]);

        it('rejects a brace that does not belong to a placeholder', function (string $path): void {
            expect(static fn() => plumberRouteFor($path))
                ->toThrow(InvalidArgumentException::class, "Invalid route pattern {$path}: unbalanced or malformed '{' or '}'");
        })->with([
            'unclosed' => ['/x/{id'],
            'unclosed with a constraint' => ['/x/{id:\\d+'],
            'closing only' => ['/x/id}'],
            'empty' => ['/x/{}'],
            'extra closing' => ['/x/{id}}'],
            'unnamed constraint' => ['/x/{:\\d+}'],
            'space in the name' => ['/x/{ id }'],
            'dash in the name' => ['/x/{a-b}'],
            'after a placeholder' => ['/{a}/b}'],
        ]);

        it('rejects a literal that a request path never contains as written', function (string $path, string $literal, string $encoded): void {
            expect(static fn() => plumberRouteFor($path))->toThrow(
                InvalidArgumentException::class,
                "Invalid route pattern {$path}: write \"{$literal}\" percent-encoded as \"{$encoded}\"",
            );
        })->with([
            'non-ASCII, static' => ['/café', '/café', '/caf%C3%A9'],
            'non-ASCII, dynamic' => ['/café/{id}', '/café', '/caf%C3%A9'],
            'non-ASCII after a placeholder' => ['/{id}/ü', '/ü', '/%C3%BC'],
            'non-ASCII, trailing' => ['/{id}/ü/x', '/ü/x', '/%C3%BC/x'],
            'space' => ['/a b', '/a b', '/a%20b'],
            'stray percent' => ['/100%', '/100%', '/100%25'],
            'quote' => ['/a"b', '/a"b', '/a%22b'],
            'bracket' => ['/a[0]', '/a[0]', '/a%5B0%5D'],
            'query' => ['/a?b', '/a?b', '/a%3Fb'],
            'fragment' => ['/a#b', '/a#b', '/a%23b'],
        ]);

        it('matches a literal written percent-encoded, as a request path carries it', function (): void {
            expect(plumberRouteFor('/caf%C3%A9')->matches('/caf%C3%A9'))->toBe([])
                ->and(plumberRouteFor('/caf%C3%A9/{id}')->matches('/caf%C3%A9/7'))->toBe(['id' => '7'])
                ->and(plumberRouteFor("/a-._~!\$&'()*+,;=:@")->matches("/a-._~!\$&'()*+,;=:@"))->toBe([]);
        });
    });

    describe('url()', function (): void {
        it('builds a static path', function (): void {
            expect(plumberRouteFor('/about')->url())->toBe('/about');
        });

        it('fills parameters, encoding them', function (string $pattern, array $params, string $expected): void {
            expect(plumberRouteFor($pattern)->url($params))->toBe($expected);
        })->with([
            'one' => ['/users/{id}', ['id' => 42], '/users/42'],
            'string' => ['/users/{id}', ['id' => 'abc'], '/users/abc'],
            'encoded' => ['/users/{name}', ['name' => 'a b/c'], '/users/a%20b%2Fc'],
            'unicode' => ['/users/{name}', ['name' => 'é'], '/users/%C3%A9'],
            'two' => ['/{a}/{b}', ['a' => 'x', 'b' => 'y'], '/x/y'],
            'float' => ['/p/{n}', ['n' => 1.5], '/p/1.5'],
            'bool' => ['/p/{n}', ['n' => true], '/p/1'],
            'mixed segment' => ['/file-{id}.txt', ['id' => 9], '/file-9.txt'],
            'dot segment' => ['/users/{id}', ['id' => '..'], '/users/%2E%2E'],
            'single dot segment' => ['/users/{id}', ['id' => '.'], '/users/%2E'],
            'dots inside a value stay' => ['/files/{name}', ['name' => 'a..b'], '/files/a..b'],
            'optional dot segment' => ['/f/{name?}', ['name' => '..'], '/f/%2E%2E'],
            'catch-all dot segments' => ['/a/{p:.+}', ['p' => '../x y/z?'], '/a/%2E%2E/x%20y/z%3F'],
            'catch-all dot segment in the middle' => ['/a/{p:.+}', ['p' => 'x/./../y'], '/a/x/%2E/%2E%2E/y'],
            'catch-all keeps slashes' => ['/files/{path:.+}', ['path' => 'a b/c/d'], '/files/a%20b/c/d'],
            'constraint' => ['/users/{id:\d+}', ['id' => 7], '/users/7'],
            'optional omitted' => ['/posts/{slug?}', [], '/posts'],
            'optional given' => ['/posts/{slug?}', ['slug' => 'x'], '/posts/x'],
            'optional empty is as good as omitted' => ['/posts/{slug?}', ['slug' => ''], '/posts'],
            'optional empty in the middle' => ['/a/{b?}/c', ['b' => ''], '/a/c'],
            'optional empty before a required one' => ['/a/{b?}/{c}', ['b' => '', 'c' => 'x'], '/a/x'],
            'only optional empty gives the root' => ['/{page?}', ['page' => ''], '/'],
            'only optional omitted gives the root' => ['/{page?}', [], '/'],
            'optional in the middle omitted' => ['/a/{b?}/c', [], '/a/c'],
            'optional omitted before a required one' => ['/a/{b?}/{c}', ['c' => 'x'], '/a/x'],
        ]);

        it('builds a URL the route matches back to the same values', function (string $value): void {
            $route = plumberRouteFor('/a/{p:.+}');

            expect($route->matches($route->url(['p' => $value])))->toBe(['p' => $value]);
        })->with(['../x y/z?', '..', 'x/./../y', 'é/ü']);

        it('does not turn an empty optional parameter into a query parameter', function (): void {
            expect(plumberRouteFor('/posts/{slug?}')->url(['slug' => '', 'page' => 2]))->toBe('/posts?page=2');
        });

        it('builds a URL that matches a route with an empty optional parameter', function (): void {
            $route = plumberRouteFor('/posts/{slug?}');

            expect($route->matches($route->url(['slug' => ''])))->toBe([]);
        });

        it('never starts with two slashes, which would name another host', function (string $pattern, array $params): void {
            expect(plumberRouteFor($pattern)->url($params))->not->toStartWith('//');
        })->with([
            'catch-all' => ['/{path:.+}', ['path' => '/evil.com/x']],
            'catch-all with several slashes' => ['/{path:.+}', ['path' => '//evil.com']],
            'constraint spanning segments' => ['/{id:[^?]+}', ['id' => '/evil.com']],
            'after an omitted optional' => ['/{a?}/{p:.+}', ['p' => '/evil.com/x']],
        ]);

        it('keeps a leading slash of a value matching back, encoded', function (string $value): void {
            $route = plumberRouteFor('/{path:.+}');

            expect($route->matches($route->url(['path' => $value])))->toBe(['path' => $value]);
        })->with(['/evil.com/x', '//evil.com', '/']);

        it('leaves a slash inside the path alone', function (): void {
            expect(plumberRouteFor('/files/{path:.+}')->url(['path' => '/a/b']))->toBe('/files//a/b');
        });

        it('turns unknown parameters into the query string', function (): void {
            $route = plumberRouteFor('/users/{id}');

            expect($route->url(['id' => 1, 'page' => 2]))->toBe('/users/1?page=2')
                ->and($route->url(['id' => 1, 'q' => 'a b', 'tags' => ['x', 'y']]))->toBe('/users/1?q=a%20b&tags%5B0%5D=x&tags%5B1%5D=y')
                ->and(plumberRouteFor('/search')->url(['q' => 'x']))->toBe('/search?q=x')
                ->and(plumberRouteFor('/{page?}')->url(['q' => 'x']))->toBe('/?q=x');
        });

        it('uses Stringable values', function (): void {
            $value = new class implements Stringable {
                public function __toString(): string
                {
                    return 'str';
                }
            };

            expect(plumberRouteFor('/x/{v}')->url(['v' => $value]))->toBe('/x/str');
        });

        it('uses Stringable values in the query string too, not their public properties', function (): void {
            $value = new class('a b') implements Stringable {
                public function __construct(
                    public readonly string $inner,
                ) {}

                public function __toString(): string
                {
                    return 'str';
                }
            };
            $empty = new class implements Stringable {
                public function __toString(): string
                {
                    return 'e';
                }
            };

            expect(plumberRouteFor('/x/{v}')->url(['v' => 1, 'q' => $value, 'r' => $empty, 'n' => 2]))
                ->toBe('/x/1?q=str&r=e&n=2');
        });

        it('rejects a missing required parameter', function (): void {
            expect(static fn() => plumberRouteFor('/users/{id}')->url())
                ->toThrow(InvalidArgumentException::class, 'Missing route parameter id.');
        });

        it('rejects an empty required parameter', function (): void {
            expect(static fn() => plumberRouteFor('/users/{id}')->url(['id' => '']))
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
