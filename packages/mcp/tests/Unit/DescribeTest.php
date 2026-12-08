<?php

declare(strict_types=1);

use NandorDudas\Plumber\Mcp\Describe;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\AddHeader;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\UserController;

it('names every kind of handler and middleware', function (): void {
    expect(Describe::callable(UserController::class))->toBe(UserController::class)
        ->and(Describe::callable([UserController::class, 'show']))->toBe(UserController::class . '::show')
        ->and(Describe::callable(new AddHeader()))->toBe(AddHeader::class)
        ->and(Describe::callable(static fn(): null => null))->toBe('Closure at ' . __FILE__ . ':' . __LINE__)
        ->and(Describe::callable(strlen(...)))->toBe('Closure');
});
