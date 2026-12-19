<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Internal\PathCompiler;
use Plumber\Routing\Internal\SplitSegment;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\Router;

/** @return array<string, string>|null */
function plumberMatchRoute(string $pattern, string $path): ?array
{
    return new RouteDefinition([Method::Get], $pattern, static fn() => null)->matches($path);
}

/** @return array<string, string>|null params of the route found through a Router (the combined Partition regexes) */
function plumberMatchRouted(string $pattern, string $path): ?array
{
    $router = new Router();
    $router->get($pattern, static fn() => null);
    $result = $router->match(Method::Get, $path);

    return $result->isOk() ? $result->unwrap()->params : null;
}

describe('split segments', function (): void {
    $cases = [
        'name.ext greedy on dots' => ['/{name}.{ext}', '/archive.tar.gz', ['name' => 'archive.tar', 'ext' => 'gz']],
        'name.ext simple' => ['/{name}.{ext}', '/a.b', ['name' => 'a', 'ext' => 'b']],
        'slug-id' => ['/{slug}-{id}', '/my-post-42', ['slug' => 'my-post', 'id' => '42']],
        'optional second, present' => ['/{a}-{b?}', '/x-y', ['a' => 'x', 'b' => 'y']],
        'optional second, empty' => ['/{a}-{b?}', '/x-', ['a' => 'x']],
        'optional second, greedy first' => ['/{a}-{b?}', '/x-y-z', ['a' => 'x-y', 'b' => 'z']],
        'optional first, absent' => ['/v{a?}x{b}', '/vxy', ['b' => 'y']],
        'optional first, present' => ['/v{a?}x{b}', '/vaxy', ['a' => 'a', 'b' => 'y']],
        'optional first, greedy' => ['/v{a?}x{b}', '/vaxxy', ['a' => 'ax', 'b' => 'y']],
        'adjacent placeholders' => ['/{a}{b}', '/abc', ['a' => 'ab', 'b' => 'c']],
        'adjacent minimal' => ['/{a}{b}', '/ab', ['a' => 'a', 'b' => 'b']],
        'literal prefix and suffix' => ['/v{a}-{b}.json', '/v1-2.json', ['a' => '1', 'b' => '2']],
        'literal prefix and suffix, greedy' => ['/v{a}-{b}.json', '/v1-2-3.json', ['a' => '1-2', 'b' => '3']],
        'three placeholders' => ['/{a}-{b}-{c}', '/1-2-3-4', ['a' => '1-2', 'b' => '3', 'c' => '4']],
        'three, optional middle' => ['/{a}-{b?}-{c}', '/1--3', ['a' => '1', 'c' => '3']],
        'in a longer path' => ['/files/{name}.{ext}/info', '/files/a.b.c/info', ['name' => 'a.b', 'ext' => 'c']],
        'two split segments' => ['/{a}-{b}/{c}.{d}', '/1-2/3.4', ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4']],
        'split segment next to a plain placeholder' => ['/{a}-{b}/{c}', '/1-2/3', ['a' => '1', 'b' => '2', 'c' => '3']],
        'with a plain placeholder first' => ['/{id}/{a}-{b}', '/7/1-2', ['id' => '7', 'a' => '1', 'b' => '2']],
    ];

    it('equals greedy per-placeholder matching', function (string $pattern, string $path, array $expected) use ($cases): void {
        expect(plumberMatchRoute($pattern, $path))->toBe($expected);
    })->with($cases);

    it('gives the same parameters through a Router (combined in a Partition)', function (string $pattern, string $path, array $expected): void {
        expect(plumberMatchRouted($pattern, $path))->toBe($expected);
    })->with($cases);

    it('does not match what the segment cannot hold', function (string $pattern, string $path): void {
        expect(plumberMatchRoute($pattern, $path))->toBeNull()
            ->and(plumberMatchRouted($pattern, $path))->toBeNull();
    })->with([
        'no literal' => ['/{name}.{ext}', '/archive'],
        'empty first' => ['/{name}.{ext}', '/.gz'],
        'empty last' => ['/{name}.{ext}', '/archive.'],
        'wrong suffix' => ['/v{a}-{b}.json', '/v1-2.xml'],
        'wrong prefix' => ['/v{a}-{b}.json', '/w1-2.json'],
        'too short for the suffix' => ['/{a}-{b}.json', '/-.json'],
        'adjacent needs two chars' => ['/{a}{b}', '/a'],
        'spans a slash' => ['/{a}-{b}', '/x/-y'],
    ]);

    it('decodes percent-encoded split values', function (): void {
        expect(plumberMatchRoute('/{a}-{b}', '/a%20b-c%2Fd'))->toBe(['a' => 'a b', 'b' => 'c/d'])
            ->and(plumberMatchRouted('/{a}-{b}', '/%C3%A9-%E2%82%AC'))->toBe(['a' => 'é', 'b' => '€']);
    });

    it('does not mistake a percent-encoded literal for the separator', function (): void {
        // The split runs on the raw path: "%2D" is not "-".
        expect(plumberMatchRoute('/{a}-{b}', '/x%2Dy-z'))->toBe(['a' => 'x-y', 'b' => 'z']);
    });

    it('takes a group name that no parameter uses', function (): void {
        $compiled = PathCompiler::compile('/{segment0}-{b}');

        expect($compiled->regex)->toContain('(?P<segment0_>')
            ->and(plumberMatchRoute('/{segment0}-{b}', '/x-y'))->toBe(['segment0' => 'x', 'b' => 'y'])
            ->and(plumberMatchRouted('/{segment0}-{b}', '/x-y'))->toBe(['segment0' => 'x', 'b' => 'y'])
            ->and(plumberMatchRoute('/{segment0}-{segment0_}', '/x-y'))->toBe(['segment0' => 'x', 'segment0_' => 'y']);
    });

    it('numbers the group of a second split segment by position', function (): void {
        $compiled = PathCompiler::compile('/{a}-{b}/{c}.{d}');

        expect($compiled->regex)->toContain('(?P<segment0>')->toContain('(?P<segment1>');
    });

    it('is matched alone when a constraint has capture groups', function (): void {
        $compiled = PathCompiler::compile('/{x:(a|b)}/{p}-{q}');

        expect($compiled->pattern)->toBeNull()
            ->and(plumberMatchRoute('/{x:(a|b)}/{p}-{q}', '/a/1-2'))->toBe(['x' => 'a', 'p' => '1', 'q' => '2'])
            ->and(plumberMatchRouted('/{x:(a|b)}/{p}-{q}', '/b/1-2-3'))->toBe(['x' => 'b', 'p' => '1-2', 'q' => '3'])
            ->and(plumberMatchRouted('/{x:(a|b)}/{p}-{q}', '/c/1-2'))->toBeNull();
    });

    it('is combined (has a positional pattern) when constraints are group-free', function (): void {
        expect(PathCompiler::compile('/{a}-{b}')->pattern)->not->toBeNull()
            ->and(PathCompiler::compile('/{a:\d+}-{b:\d+}')->pattern)->not->toBeNull();
    });

    it('does not split segments with a constraint, an optional slash or a single placeholder', function (): void {
        foreach (['/{a:\d+}-{b}', '/{a}-{b}/{c?}', '/x-{a}', '/{a}'] as $pattern) {
            expect(PathCompiler::compile($pattern)->regex)->not->toContain('(?P<segment');
        }
    });

    it('splits a segment closed by an optional slash only when the next segment is mandatory', function (): void {
        expect(plumberMatchRoute('/{a}-{b}/{c}', '/1-2/3'))->toBe(['a' => '1', 'b' => '2', 'c' => '3'])
            ->and(plumberMatchRoute('/{a}-{b}/{c?}', '/1-2'))->toBe(['a' => '1', 'b' => '2'])
            ->and(plumberMatchRoute('/{a}-{b}/{c?}', '/1-2/3'))->toBe(['a' => '1', 'b' => '2', 'c' => '3']);
    });

    it('lets two routes combined in one Partition each keep their own split', function (): void {
        $router = new Router();
        $router->get('/f/{a}-{b}', static fn() => 'first')->name('dash');
        $router->get('/f/{a}.{b}', static fn() => 'second')->name('dot');

        $dash = $router->match(Method::Get, '/f/x-y-z')->unwrap();
        $dot = $router->match(Method::Get, '/f/x.y.z')->unwrap();

        expect($dash->route->name)->toBe('dash')->and($dash->params)->toBe(['a' => 'x-y', 'b' => 'z'])
            ->and($dot->route->name)->toBe('dot')->and($dot->params)->toBe(['a' => 'x.y', 'b' => 'z']);
    });
});

describe('SplitSegment', function (): void {
    it('is only built for two or more variables', function (): void {
        expect(SplitSegment::of([]))->toBeNull()
            ->and(SplitSegment::of(['x', ['name' => 'a', 'optional' => false]]))->toBeNull()
            ->and(SplitSegment::of([['name' => 'a', 'optional' => false], '-', ['name' => 'b', 'optional' => false]]))
            ->toBeInstanceOf(SplitSegment::class);
    });

    it('concatenates adjacent literal tokens', function (): void {
        $segment = SplitSegment::of(['v', '1', ['name' => 'a', 'optional' => false], '-', '-', ['name' => 'b', 'optional' => true], '.', 'json']);

        expect($segment?->split('v1x--y.json'))->toBe(['a' => 'x', 'b' => 'y']);
    });

    it('cuts a matching segment from the right and keeps the order', function (): void {
        $segment = SplitSegment::of([['name' => 'a', 'optional' => false], '.', ['name' => 'b', 'optional' => false]]);

        expect($segment?->split('x.y.z'))->toBe(['a' => 'x.y', 'b' => 'z'])
            ->and(array_keys($segment?->split('x.y.z') ?? []))->toBe(['a', 'b']);
    });

    it('omits optional variables that matched nothing', function (): void {
        $segment = SplitSegment::of([['name' => 'a', 'optional' => true], '-', ['name' => 'b', 'optional' => true]]);

        expect($segment?->split('-'))->toBe([])
            ->and($segment?->split('x-'))->toBe(['a' => 'x'])
            ->and($segment?->split('-y'))->toBe(['b' => 'y']);
    });

    it('builds the group around its regex, named after the position', function (): void {
        $segment = SplitSegment::of([['name' => 'a', 'optional' => false], '-', ['name' => 'b', 'optional' => false]]);
        [$named, $positional, $captures] = $segment->compile(3, ['a', 'b', 'segment3']);

        expect($named)->toStartWith('(?P<segment3_>')
            ->and($positional)->toStartWith('(')
            ->and($captures)->toHaveCount(1)
            ->and($captures[0][0])->toBe('segment3_')
            ->and($captures[0][1])->toBe($segment);
    });

    it('refuses to cut a segment its regex would not have matched', function (): void {
        $segment = SplitSegment::of([['name' => 'a', 'optional' => false], '-', ['name' => 'b', 'optional' => false]]);

        expect(static fn() => $segment?->split('nodash'))->toThrow(LogicException::class, 'does not match its pattern');
    });
});
