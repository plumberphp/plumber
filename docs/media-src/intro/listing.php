<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Events\Events;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;

require __DIR__ . '/vendor/autoload.php';

$container = new Container();

$container->set(
    ClockInterface::class,
    static fn(): ClockInterface => new SystemClock(),
);
$container->set(
    RequireApiKey::class,
    static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')),
);

$app = new App($container, debug: getenv('APP_DEBUG') === 'true');

$app->middleware(RequestId::class, JsonBodyParser::class);

$app->controllers(HomeController::class, UserController::class);

$app->extend($events = new Events());
$events->listen(UserRegistered::class, LogRegistration::class);

$app->get('/up', static fn(): array => ['status' => 'ok']);

$app->group(
    '/admin',
    static function (Router $routes): void {
        $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy'])
            ->name('admin.users.destroy');
    },
    middleware: [RequireApiKey::class],
);

return $app;
