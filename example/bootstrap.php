<?php

declare(strict_types=1);

use App\Http\Controller\HomeController;
use App\Http\Controller\UserController;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\RequireApiKey;
use App\Shared\Contract\ClockInterface;
use App\Shared\SystemClock;
use App\User\Contract\UserRepositoryInterface;
use App\User\Event\UserRegistered;
use App\User\Listener\LogRegistration;
use App\User\Repository\InMemoryUserRepository;
use App\User\Repository\PdoUserRepository;
use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Database;
use NandorDudas\Plumber\Database\Driver\MySql;
use NandorDudas\Plumber\Database\Error\InvalidSetting;
use NandorDudas\Plumber\Database\Error\MissingSetting;
use NandorDudas\Plumber\Middleware\JsonBodyParser;
use NandorDudas\Plumber\Routing\Router;

require __DIR__ . '/vendor/autoload.php';

// Composition root: the only place that knows concrete classes. Everything else asks for
// interfaces (UserRepositoryInterface, ClockInterface, DatabaseInterface, RouterInterface, PSR-3/PSR-17) and the
// container injects what is bound here. Runs once per worker in worker mode.
$container = new Container();

$container->set(
    DatabaseInterface::class,
    static fn(): DatabaseInterface => new Database(MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException(match (true) {
            $e instanceof MissingSetting => "Set the {$e->name} environment variable.",
            default => "The {$e->name} environment variable {$e->reason}.",
        }),
    )),
);
$container->set(ClockInterface::class, static fn(): ClockInterface => new SystemClock());
$container->set(UserRepositoryInterface::class, static fn(Container $c): UserRepositoryInterface => match (getenv(
    'USER_STORAGE',
)) {
    'memory' => new InMemoryUserRepository(),
    default => $c->make(PdoUserRepository::class), // autowired: DatabaseInterface comes from the binding above
});
// Configuration can't be autowired, so this middleware gets an explicit factory.
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

// Global middleware, outermost first (the framework renders errors around all of them).
$app->middleware(RequestId::class, JsonBodyParser::class);

// Attribute routes.
$app->controllers(HomeController::class, UserController::class);

// Side effects of a use case listen to its events; a class listener is built only when its event happens.
$app->listen(UserRegistered::class, LogRegistration::class);

// Closure route.
$app->get('/up', static fn(): array => ['status' => 'ok']);

// A group: shared prefix and route middleware.
$app->group(
    '/admin',
    static function (Router $routes): void {
        $routes->delete('/users/{id:\d+}', [UserController::class, 'destroy'])->name('admin.users.destroy');
    },
    middleware: [RequireApiKey::class],
);

return $app;
