<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Internal\CompiledMatcher;
use NandorDudas\Plumber\Routing\Internal\MethodTable;
use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\Router;

function tableRoute(string $path, Method $method = Method::Get): Route
{
    return new Route([$method], $path, static fn() => null);
}

describe('MethodTable', function (): void {
    it('is not confused by a route set that is all static or empty', function (): void {
        $table = MethodTable::of([0 => tableRoute('/a')]);

        expect($table->find('/a')?->route->path)->toBe('/a')
            ->and(MethodTable::of([])->find('/a'))->toBeNull();
    });

    it('serves static routes from a map, first registered wins', function (): void {
        $first = tableRoute('/s');
        $table = MethodTable::of([0 => tableRoute('/dyn/{x}'), 1 => $first, 2 => tableRoute('/s')]);

        expect($table->find('/s')?->route)->toBe($first)
            ->and($table->find('/s')?->params)->toBe([])
            ->and($table->find('/nope'))->toBeNull();
    });

    it('keys by the registration index it was given', function (): void {
        $late = tableRoute('/x/{id}');
        $table = MethodTable::of([7 => $late]);

        expect($table->find('/x/1')?->route)->toBe($late);
    });

    it('resolves numeric literal prefixes', function (): void {
        $slug = tableRoute('/2024/{slug}');
        $zero = tableRoute('/0/{x}');
        $deep = tableRoute('/2024/05/{day}');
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
        $root = tableRoute('/{slug}');
        $table = MethodTable::of([0 => $root, 1 => tableRoute('/a/b/{c}')]);

        expect($table->find('/x')?->route)->toBe($root)
            ->and($table->find('/'))->toBeNull()
            ->and($table->find('/a/b/'))->toBeNull()
            ->and($table->find('/a/b/c')?->params)->toBe(['c' => 'c']);
    });

    it('tries every prefix up to the deepest partition, and no deeper', function (): void {
        $shallow = tableRoute('/{x}/{y}/{z}');
        $deep = tableRoute('/a/b/c/{d}');
        $table = MethodTable::of([0 => $shallow, 1 => $deep]);

        expect($table->find('/a/b/c/d')?->route)->toBe($deep)
            ->and($table->find('/a/b/c/d')?->params)->toBe(['d' => 'd'])
            ->and($table->find('/q/r/s')?->route)->toBe($shallow);
    });

    it('resolves a very deep path with bounded memory', function (): void {
        $router = new Router();
        $router->any('/a/{x}', static fn() => null);
        $router->any('/{slug}', static fn() => null);
        $router->any('/a/b/c/{d}', static fn() => null);
        $path = str_repeat('/a', 128000);

        gc_collect_cycles();
        $before = memory_get_peak_usage();
        $result = $router->match(Method::Get, $path);
        $growth = memory_get_peak_usage() - $before;

        expect($result->isErr())->toBeTrue()
            ->and($growth)->toBeLessThan(8 * 1024 * 1024);
    });

    it('still matches a deep path that a route does cover', function (): void {
        $router = new Router();
        $router->any('/{path:.+}', static fn() => null);
        $path = str_repeat('/a', 128000);

        $found = $router->match(Method::Get, $path)->unwrap();

        expect($found->params['path'])->toBe(substr($path, 1));
    });
});

describe('CompiledMatcher', function (): void {
    it('builds one table per method and answers any()', function (): void {
        $get = tableRoute('/g/{id}');
        $post = tableRoute('/p/{id}', Method::Post);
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
