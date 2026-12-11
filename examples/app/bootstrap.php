<?php

declare(strict_types=1);

use App\Extension\ApiAuth\ApiAuth;
use App\Extension\ApiAuth\Middleware\Authenticate;
use App\Extension\ApiAuth\Middleware\RequireScope;
use App\Extension\ApiAuth\ValueObject\ApiKeys;
use App\Extension\Health\Check\DatabaseCheck;
use App\Extension\Health\Health;
use App\Extension\Tracing\Tracing;
use App\Generated\User;
use App\Http\Controller\EventController;
use App\Http\Controller\HomeController;
use App\Http\Controller\PageController;
use App\Http\Controller\TaskController;
use App\Http\Controller\UserController;
use App\Http\Controller\UserResourceController;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\RequireApiKey;
use App\JsonApi\JsonApiMiddleware;
use App\Shared\Contract\ClockInterface;
use App\Shared\SystemClock;
use App\Task\Contract\TaskRepositoryInterface;
use App\Task\Repository\PdoTaskRepository;
use App\User\Contract\UserRepositoryInterface;
use App\User\Event\UserRegistered;
use App\User\Listener\LogRegistration;
use App\User\Repository\InMemoryUserRepository;
use App\User\Repository\PdoUserRepository;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Error\InvalidSetting;
use Plumber\Database\Error\MissingSetting;
use Plumber\Events\Events;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;

require __DIR__ . '/vendor/autoload.php';

// Composition root: the only place that knows concrete classes. Everything else asks for
// interfaces (UserRepositoryInterface, ClockInterface, DatabaseInterface, RouterInterface, PSR-3/PSR-17) and the
// container injects what is bound here. Runs once per worker in worker mode.
$container = new Container();

$container->set(
    DatabaseInterface::class,
    static fn(): DatabaseInterface => new Database(MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException($e->message),
    )),
);
$container->set(ClockInterface::class, static fn(): ClockInterface => new SystemClock());
$container->set(UserRepositoryInterface::class, static fn(Container $c): UserRepositoryInterface => match (getenv(
    'USER_STORAGE',
)) {
    'memory' => new InMemoryUserRepository(),
    default => $c->make(PdoUserRepository::class), // autowired: DatabaseInterface comes from the binding above
});
// Tasks need the database: the realtime feed is shared by every worker, so there is no in-memory variant.
$container->set(TaskRepositoryInterface::class, static fn(Container $c): TaskRepositoryInterface => $c->make(
    PdoTaskRepository::class,
));
// Configuration can't be autowired, so this middleware gets an explicit factory.
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

// Extensions: each registers its services, middleware or routes on the app, once, at boot.
// API_KEYS lists "name:key:scopes" entries (see ApiKeys::parse()); without it, API_KEY is one key with every scope.
$apiKeys = (string) getenv('API_KEYS');
$apiKey = (string) getenv('API_KEY');
if ($apiKeys === '' && $apiKey !== '') {
    $apiKeys = "default:{$apiKey}:users:read users:write";
}

$app->extend(
    new Tracing(), // traceparent in, traceresponse and Server-Timing out, one log line per request
    new Health(['database' => DatabaseCheck::class]), // GET /health/live, GET /health/ready
    new ApiAuth(ApiKeys::parse($apiKeys)),
);

// Global middleware, outermost first (the framework renders errors around all of them).
$app->middleware(RequestId::class, JsonBodyParser::class);

// Attribute routes.
$app->controllers(
    EventController::class,
    HomeController::class,
    PageController::class,
    TaskController::class,
    UserController::class,
);

// Side effects of a use case listen to its events; a class listener is built only when its event happens.
$app->extend($events = new Events());
$events->listen(UserRegistered::class, LogRegistration::class);

// Closure route.
$app->get('/up', static fn(): array => ['status' => 'ok']);

// A group: shared prefix and route middleware.
$app->group(
    '/admin',
    static function (Router $routes): void {
        $routes->delete('/users/{id:\d+}', User::destroy)->name('admin.users.destroy');
    },
    middleware: [RequireApiKey::class],
);

// The same users as a JSON:API resource: cursor pagination, ETags, optimistic concurrency. JsonApiMiddleware renders
// the group's errors as JSON:API error objects, or RFC 9457 problem details when the client asks for those.
$app->group(
    '/v1',
    static function (Router $routes): void {
        $routes->controllers(UserResourceController::class);
    },
    middleware: [
        JsonApiMiddleware::class,
        Authenticate::class,
        new RequireScope(read: 'users:read', write: 'users:write'),
    ],
);

return $app;
