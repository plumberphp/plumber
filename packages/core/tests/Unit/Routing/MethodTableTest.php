<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Internal\CompiledMatcher;
use Plumber\Routing\Internal\MethodTable;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\Router;

function plumberTableRoute(string $path, Method $method = Method::Get): RouteDefinition
{
    return new RouteDefinition([$method], $path, static fn() => null);
}

function plumberTableState(MethodTable $table, string $property): mixed
{
    return new ReflectionProperty(MethodTable::class, $property)->getValue($table);
}

describe('MethodTable', function (): void {
    it('is not confused by a route set that is all static or empty', function (): void {
        $table = MethodTable::of([0 => plumberTableRoute('/a')]);

        expect($table->find('/a')?->route->path)->toBe('/a')
            ->and(MethodTable::of([])->find('/a'))->toBeNull();
    });

    it('serves static routes from a map, first registered wins', function (): void {
        $first = plumberTableRoute('/s');
        $table = MethodTable::of([0 => plumberTableRoute('/dyn/{x}'), 1 => $first, 2 => plumberTableRoute('/s')]);

        expect($table->find('/s')?->route)->toBe($first)
            ->and($table->find('/s')?->params)->toBe([])
            ->and($table->find('/nope'))->toBeNull();
    });

    it('keys by the registration index it was given', function (): void {
        $late = plumberTableRoute('/x/{id}');
        $table = MethodTable::of([7 => $late]);

        expect($table->find('/x/1')?->route)->toBe($late);
    });

    it('resolves numeric literal prefixes', function (): void {
        $slug = plumberTableRoute('/2024/{slug}');
        $zero = plumberTableRoute('/0/{x}');
        $deep = plumberTableRoute('/2024/05/{day}');
        $table = MethodTable::of([0 => $slug, 1 => $zero, 2 => $deep]);

        expect($table->find('/2024/hello')?->route)->toBe($slug)
            ->and($table->find('/2024/hello')?->params)->toBe(['slug' => 'hello'])
            ->and($table->find('/0/z')?->route)->toBe($zero)
            ->and($table->find('/2024/05/17')?->route)->toBe($deep)
            ->and($table->find('/2025/hello'))->toBeNull();
    });

    it('resolves a numeric prefix through a Router', function (): void {
        $router = new Router();
        $route = $router->get('/2024/{slug}', static fn() => null);

        expect($router->match(Method::Get, '/2024/post')->unwrap()->route)->toBe($route);
    });

    it('resolves a path with a trailing slash and the root', function (): void {
        $root = plumberTableRoute('/{slug}');
        $table = MethodTable::of([0 => $root, 1 => plumberTableRoute('/a/b/{c}')]);

        expect($table->find('/x')?->route)->toBe($root)
            ->and($table->find('/'))->toBeNull()
            ->and($table->find('/a/b/'))->toBeNull()
            ->and($table->find('/a/b/c')?->params)->toBe(['c' => 'c']);
    });

    it('tries every prefix up to the deepest partition, and no deeper', function (): void {
        $shallow = plumberTableRoute('/{x}/{y}/{z}');
        $deep = plumberTableRoute('/a/b/c/{d}');
        $table = MethodTable::of([0 => $shallow, 1 => $deep]);

        expect($table->find('/a/b/c/d')?->route)->toBe($deep)
            ->and($table->find('/a/b/c/d')?->params)->toBe(['d' => 'd'])
            ->and($table->find('/q/r/s')?->route)->toBe($shallow);
    });

    it('partitions dynamic routes by literal prefix, trying no prefix deeper than the deepest', function (): void {
        $table = MethodTable::of([
            0 => plumberTableRoute('/a/{x}'),
            1 => plumberTableRoute('/a/b/{y}'),
            2 => plumberTableRoute('/{z}'),
            3 => plumberTableRoute('/static'),
        ]);
        $rootOnly = MethodTable::of([0 => plumberTableRoute('/{z}')]);

        expect(array_keys(plumberTableState($table, 'partitions')))->toEqualCanonicalizing(['a', 'a/b', ''])
            ->and(array_keys(plumberTableState($table, 'static')))->toBe(['/static'])
            ->and(plumberTableState($table, 'depth'))->toBe(2)
            ->and(array_keys(plumberTableState($rootOnly, 'partitions')))->toBe([''])
            ->and(plumberTableState($rootOnly, 'depth'))->toBe(0);
    });

    it('resolves a very deep path with bounded memory', function (): void {
        $router = new Router();
        $router->any('/a/{x}', static fn() => null);
        $router->any('/{slug}', static fn() => null);
        $router->any('/a/b/c/{d}', static fn() => null);
        $path = str_repeat('/a', 128_000);

        gc_collect_cycles();
        $before = memory_get_peak_usage();
        $result = $router->match(Method::Get, $path);
        $growth = memory_get_peak_usage() - $before;

        expect($result->isErr())->toBeTrue()
            ->and($growth)->toBeLessThan(8 * 1_024 * 1_024);
    });

    it('still matches a deep path that a route does cover', function (): void {
        $router = new Router();
        $router->any('/{path:.+}', static fn() => null);
        $path = str_repeat('/a', 128_000);

        $found = $router->match(Method::Get, $path)->unwrap();

        expect($found->params['path'])->toBe(substr($path, 1));
    });
});

describe('CompiledMatcher', function (): void {
    it('builds one table per method and answers any()', function (): void {
        $get = plumberTableRoute('/g/{id}');
        $post = plumberTableRoute('/p/{id}', Method::Post);
        $matcher = new CompiledMatcher([$get, $post]);

        expect($matcher->find(Method::Get, '/g/1')?->route)->toBe($get)
            ->and($matcher->find(Method::Get, '/p/1'))->toBeNull()
            ->and($matcher->find(Method::Post, '/p/1')?->route)->toBe($post)
            // HEAD is served by the GET route.
            ->and($matcher->find(Method::Head, '/g/1')?->route)->toBe($get)
            ->and($matcher->any('/g/1'))->toBeTrue()
            ->and($matcher->any('/p/1'))->toBeTrue()
            ->and($matcher->any('/nothing'))->toBeFalse();
    });
});

describe('MethodTable combined regexes', function (): void {
    it('finds the first registered route across more routes than one regex holds', function (): void {
        $router = new Router();
        $routes = [];
        foreach (range(0, 149) as $i) {
            $routes[$i] = $router->get("/n/{a}/{$i}", static fn() => $i);
        }

        $late = $router->get('/n/{a}/{b}', static fn() => 'late');

        foreach ([0, 63, 64, 65, 128, 149] as $i) {
            $match = $router->match(Method::Get, "/n/x/{$i}")->unwrap();

            expect($match->route)->toBe($routes[$i])->and($match->params)->toBe(['a' => 'x']);
        }

        $match = $router->match(Method::Get, '/n/x/zzz')->unwrap();

        expect($match->route)->toBe($late)->and($match->params)->toBe(['a' => 'x', 'b' => 'zzz']);
    });
});
