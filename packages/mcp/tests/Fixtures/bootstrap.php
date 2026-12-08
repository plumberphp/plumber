<?php

declare(strict_types=1);

use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\AddHeader;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\Greeter;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\PoliteGreeter;
use NandorDudas\Plumber\Mcp\Tests\Fixtures\UserController;
use NandorDudas\Plumber\Middleware\JsonBodyParser;
use NandorDudas\Plumber\Routing\Router;

echo 'Output a bootstrap must not leak into the JSON-RPC stream.';

$container = new Container();
$container->set(Greeter::class, static fn(): Greeter => new PoliteGreeter());

$app = new App($container);
$app->middleware(JsonBodyParser::class);
$app->get('/up', static fn(): array => ['status' => 'ok'])->name('up');
$app->controllers(UserController::class);
$app->group(
    '/admin',
    static function (Router $routes): void {
        $routes->delete('/users/{id:\d+}', static fn(int $id): null => null)->name('admin.users.destroy');
    },
    middleware: [AddHeader::class],
);

return $app;
