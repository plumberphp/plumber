<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Routing\Error\RouteNotFound;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\Router;

/**
 * Matches through a Router (the combined regex) and through RouteDefinition::matches (the route's own regex).
 *
 * @return array{array<string, string>|null, array<string, string>|null, float}
 */
function plumberBacktrackingProbe(string $pattern, string $path): array
{
    $router = new Router();
    $router->get($pattern, static fn() => null);

    $start = microtime(true);
    $result = $router->match(Method::Get, $path);
    $routed = $result->isOk() ? $result->unwrap()->params : null;
    $alone = new RouteDefinition([Method::Get], $pattern, static fn() => null)->matches($path);

    return [$routed, $alone, microtime(true) - $start];
}

// The tests are about what happens at PHP's default limit, whatever the runner's php.ini says.
beforeEach(function (): void {
    $this->backtrackLimit = ini_set('pcre.backtrack_limit', '1000000');
});

afterEach(function (): void {
    ini_set('pcre.backtrack_limit', (string) $this->backtrackLimit);
});

describe('linear matching of segments with several placeholders', function (): void {
    it('neither throws nor hangs on a long run of separators', function (string $pattern, string $tail): void {
        $path = '/' . str_repeat('-', 20_000) . $tail;

        [$routed, $alone, $seconds] = plumberBacktrackingProbe($pattern, $path);

        expect($routed)->toBeNull()
            ->and($alone)->toBeNull()
            ->and($seconds)->toBeLessThan(2.0);
    })->with([
        '{a}-{b} then slash' => ['/{a}-{b}', '/'],
        '{a}-{b} then wrong suffix' => ['/{a}-{b}', '/x'],
        '{a}-{b}.json then slash' => ['/{a}-{b}.json', '/'],
        '{a}-{b}.json then .jsox' => ['/{a}-{b}.json', '.jsox'],
        '{a}-{b?} then slash' => ['/{a}-{b?}', '/'],
    ]);

    it('finds the right split in a long run of separators', function (): void {
        [$routed, $alone, $seconds] = plumberBacktrackingProbe('/{a}-{b?}', '/' . str_repeat('-', 20_000) . '.jsox');

        expect($routed)->not->toBeNull()
            ->and($routed['a'])->toBe(str_repeat('-', 19_999))
            ->and($routed['b'])->toBe('.jsox')
            ->and($alone)->toBe($routed)
            ->and($seconds)->toBeLessThan(2.0);
    });

    it('matches a long run of dashes as a={n-1} dashes, b=one', function (): void {
        // "/-----": the first variable is as long as possible, the second needs one character.
        [$routed, $alone] = plumberBacktrackingProbe('/{a}-{b}', '/' . str_repeat('-', 20_000));

        expect($routed)->toBe(['a' => str_repeat('-', 19_998), 'b' => '-'])->and($alone)->toBe($routed);
    });

    it('matches {a}-{b}.{c} when the dashes come after the dot', function (): void {
        [$routed, $alone, $seconds] = plumberBacktrackingProbe('/{a}-{b}.{c}', '/p-q.r' . str_repeat('-', 8_000));

        expect($routed)->toBe(['a' => 'p', 'b' => 'q', 'c' => 'r' . str_repeat('-', 8_000)])
            ->and($alone)->toBe($routed)
            ->and($seconds)->toBeLessThan(2.0);
    });

    it('stays linear in a split segment that follows a constrained or optional-slash one', function (
        string $pattern,
        string $prefix,
    ): void {
        [$routed, $alone] = plumberBacktrackingProbe($pattern, $prefix . str_repeat('-', 20_000) . '/');

        expect($routed)->toBeNull()->and($alone)->toBeNull();
    })->with([
        'after a constrained placeholder' => ['/{id:\d+}/{a}-{b}', '/1/'],
        'after an optional-slash placeholder' => ['/{x?}/{a}-{b}', '/x/'],
    ]);

    it('reports 404 for a split segment that fails, with the default backtrack limit', function (): void {
        $router = new Router();
        $router->get('/{a}-{b}', static fn() => null);
        $result = $router->match(Method::Get, '/' . str_repeat('-', 20_000) . '/');

        expect($result->isErr())->toBeTrue()
            ->and($result->unwrapErr())->toBeInstanceOf(RouteNotFound::class);
    });
});

describe('documented limitation: loud failure, never a silent 404', function (): void {
    // Segments mixing several placeholders with a custom constraint, or followed by an optional "/{x?}", still
    // backtrack; they must fail with a RuntimeException (a logged 500), see docs/reference/security.md.
    it('throws a RuntimeException from RouteDefinition::matches', function (string $pattern, string $path): void {
        $route = new RouteDefinition([Method::Get], $pattern, static fn() => null);

        expect(static fn() => $route->matches($path))->toThrow(RuntimeException::class, 'Route matching failed');
    })->with([
        'custom constraints' => ['/{a:[a-z-]+}-{b:[a-z-]+}', '/' . str_repeat('-', 20_000) . 'x/'],
        'optional slash placeholder after it' => ['/{a}-{b}/{x?}', '/' . str_repeat('-', 20_000) . '/'],
    ]);

    it('throws a RuntimeException through a Router too', function (): void {
        $router = new Router();
        $router->get('/{a:[a-z-]+}-{b:[a-z-]+}', static fn() => null);

        expect(static fn() => $router->match(Method::Get, '/' . str_repeat('-', 20_000) . 'x/'))
            ->toThrow(RuntimeException::class, 'Route matching failed');
    });
});
