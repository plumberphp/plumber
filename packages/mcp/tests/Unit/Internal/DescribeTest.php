<?php

declare(strict_types=1);

use Plumber\Http\Enum\Method;
use Plumber\Mcp\Internal\Describe;
use Plumber\Mcp\Tests\Fixtures\AddHeader;
use Plumber\Mcp\Tests\Fixtures\UserController;
use Plumber\Routing\Router;

it('names every kind of handler and middleware', function (): void {
    expect(Describe::callable(UserController::class))->toBe(UserController::class)
        ->and(Describe::callable([UserController::class, 'show']))->toBe(UserController::class . '::show')
        ->and(Describe::callable(new AddHeader()))->toBe(AddHeader::class)
        ->and(Describe::callable(static fn(): null => null))->toBe('Closure at ' . __FILE__ . ':' . __LINE__)
        ->and(Describe::callable(strlen(...)))->toBe('Closure');
});

it('describes a nameless route that answers several methods', function (): void {
    $route = new Router()->map([Method::Get, Method::Post], '/items', [UserController::class, 'store']);

    expect(Describe::route($route))->toBe([
        'methods' => ['GET', 'POST'],
        'path' => '/items',
        'name' => null,
        'handler' => UserController::class . '::store',
        'middleware' => [],
    ]);
});
