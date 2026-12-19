<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Internal\CompiledMatcher;
use Plumber\Routing\RouteDefinition;

function plumberMatcherTables(CompiledMatcher $matcher): array
{
    return new ReflectionProperty($matcher, 'tables')->getValue($matcher);
}

describe('CompiledMatcher', function (): void {
    it('shares one table between the methods every route allows', function (): void {
        $matcher = new CompiledMatcher([
            new RouteDefinition([Method::Get], '/a', static fn() => 1),
            new RouteDefinition([Method::Get], '/b/{id}', static fn() => 2),
        ]);

        expect($matcher->find(Method::Get, '/b/1')?->route->path)->toBe('/b/{id}')
            ->and($matcher->find(Method::Head, '/a')?->route->path)->toBe('/a')
            ->and($matcher->any('/nope'))->toBeFalse()
            ->and(plumberMatcherTables($matcher))->toHaveCount(3);

        $tables = plumberMatcherTables($matcher);

        expect($tables['GET'])->toBe($tables['*'])->and($tables['HEAD'])->toBe($tables['*']);
    });

    it('keeps a table per method when the routes differ by method', function (): void {
        $matcher = new CompiledMatcher([
            new RouteDefinition([Method::Get], '/a', static fn() => 1),
            new RouteDefinition([Method::Post], '/a', static fn() => 2),
        ]);

        expect($matcher->find(Method::Get, '/a')?->route->methods)->toBe([Method::Get])
            ->and($matcher->find(Method::Post, '/a')?->route->methods)->toBe([Method::Post])
            ->and($matcher->any('/a'))->toBeTrue();

        $tables = plumberMatcherTables($matcher);

        expect($tables['GET'])->not->toBe($tables['*'])->and($tables['POST'])->not->toBe($tables['GET']);
    });
});
