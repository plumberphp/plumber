<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Mcp\Tests\Fixtures\AddHeader;
use Plumber\Mcp\Tests\Fixtures\Greeter;
use Plumber\Mcp\Tests\Fixtures\PoliteGreeter;
use Plumber\Mcp\Tests\Fixtures\UserController;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;

echo 'Output a bootstrap must not leak into the JSON-RPC stream.';

$container = new Container();
$container->set(Greeter::class, static fn(): Greeter => new PoliteGreeter());
$container->set('broken.db', static fn(): never => throw new RuntimeException('No database at mysql://app:hunter2@db/x'));

$app = new App($container, debug: true); // plumber-mcp refuses an app without it, unless --allow-production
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
