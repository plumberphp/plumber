<?php

declare(strict_types=1);

use App\Extension\ApiAuth\ApiAuth;
use App\Extension\ApiAuth\Middleware\Authenticate;
use App\Extension\ApiAuth\Middleware\RequireScope;
use App\Extension\ApiAuth\ValueObject\ApiKeys;
use App\Extension\Health\Check\DatabaseCheck;
use App\Extension\Health\Health;
use App\Extension\Idempotency\Idempotency;
use App\Extension\Idempotency\Middleware\Idempotent;
use App\Extension\Idempotency\Store\InMemoryIdempotencyStore;
use App\Extension\Idempotency\Store\PdoIdempotencyStore;
use App\Extension\RateLimit\Middleware\Throttle;
use App\Extension\RateLimit\RateLimiting;
use App\Extension\RateLimit\Store\InMemoryRateLimitStore;
use App\Extension\RateLimit\Store\PdoRateLimitStore;
use App\Extension\RateLimit\Store\RedisRateLimitStore;
use App\Extension\Tracing\Tracing;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use App\Extension\Webhooks\Webhooks;
use App\Generated\User;
use App\Http\Controller\EventController;
use App\Http\Controller\HomeController;
use App\Http\Controller\OrderController;
use App\Http\Controller\PageController;
use App\Http\Controller\TaskController;
use App\Http\Controller\UserController;
use App\Http\Controller\UserResourceController;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\RequireApiKey;
use App\JsonApi\JsonApiMiddleware;
use App\Order\Contract\OrderIntakeInterface;
use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Event\OrderAccepted;
use App\Order\Intake\InlineOrderIntake;
use App\Order\Intake\QueuedOrderIntake;
use App\Order\Repository\InMemoryOrderRepository;
use App\Order\Repository\RedisOrderRepository;
use App\Shared\Contract\ClockInterface;
use App\Shared\SystemClock;
use App\Task\Contract\TaskRepositoryInterface;
use App\Task\Repository\PdoTaskRepository;
use App\User\Contract\UserRepositoryInterface;
use App\User\Event\UserRegistered;
use App\User\Listener\LogRegistration;
use App\User\Listener\SendUserWebhook;
use App\User\Repository\CachedUserRepository;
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
use Plumber\RabbitMq\EventPublisher;
use Plumber\RabbitMq\RabbitMq;
use Plumber\Redis\Redis;
use Plumber\Routing\Router;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;

require __DIR__ . '/vendor/autoload.php';

// Composition root: the only place that knows concrete classes. Everything else asks for
// interfaces (UserRepositoryInterface, ClockInterface, DatabaseInterface, RouterInterface, PSR-3/PSR-17) and the
// container injects what is bound here. Runs once per worker in worker mode.
$container = new Container();
// USER_STORAGE=memory (tests, a quick try) keeps everything in the worker; anything else needs the database.
$memory = getenv('USER_STORAGE') === 'memory';

$container->set(
    DatabaseInterface::class,
    static fn(): DatabaseInterface => new Database(MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException($e->message),
    )),
);
$container->set(ClockInterface::class, static fn(): ClockInterface => new SystemClock());
// REDIS_URL (redis://redis:6379/0) moves the shared state, here the user cache, the rate limit counters and the
// orders, from the worker's memory or the database to Redis. RABBITMQ_URL (amqp://user:pass@rabbitmq:5672) moves order
// intake off the request path: the webhook queues it and bin/worker.php processes it. Both are optional.
$redisUrl = (string) getenv('REDIS_URL');
$rabbitUrl = (string) getenv('RABBITMQ_URL');
$container->set(UserRepositoryInterface::class, static function (Container $c) use (
    $memory,
    $redisUrl,
): UserRepositoryInterface {
    $users = $memory ? new InMemoryUserRepository() : $c->make(PdoUserRepository::class); // autowired: DatabaseInterface comes from the binding above

    // With Redis, reads go through its PSR-16 cache (stale-if-error, see CachedUserRepository).
    return $redisUrl === ''
        ? $users
        : new CachedUserRepository($users, $c->make(CacheInterface::class), $c->make(ClockInterface::class));
});
// Tasks need the database: the realtime feed is shared by every worker, so there is no in-memory variant.
$container->set(TaskRepositoryInterface::class, static fn(Container $c): TaskRepositoryInterface => $c->make(
    PdoTaskRepository::class,
));
$container->set(OrderRepositoryInterface::class, static fn(Container $c): OrderRepositoryInterface => $redisUrl !== ''
    ? new RedisOrderRepository($c->make(ClientInterface::class))
    : $c->make(InMemoryOrderRepository::class));
$container->set(OrderIntakeInterface::class, static fn(Container $c): OrderIntakeInterface => $rabbitUrl !== ''
    ? $c->make(QueuedOrderIntake::class)
    : $c->make(InlineOrderIntake::class));
// Configuration can't be autowired, so this middleware gets an explicit factory.
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));

// Extensions: each registers its services, middleware or routes on the app, once, at boot.
// API_KEYS lists "name:key:scopes" entries (see ApiKeys::parse()); without it, API_KEY is one key with every scope.
$apiKeys = (string) getenv('API_KEYS');
$apiKey = (string) getenv('API_KEY');
$keys =
    $apiKeys === '' && $apiKey !== ''
        ? ApiKeys::single('default', $apiKey, ['users:read', 'users:write']) // the bare key: never parsed
        : ApiKeys::parse($apiKeys);

// RATE_LIMIT is requests per minute and API key (default 120).
$rateLimit = (int) getenv('RATE_LIMIT');

$app->extend(
    new Tracing(), // traceparent in, traceresponse and Server-Timing out, one log line per request
    new Health(['database' => DatabaseCheck::class]), // GET /health/live, GET /health/ready
    new ApiAuth($keys),
    new Idempotency($memory ? InMemoryIdempotencyStore::class : PdoIdempotencyStore::class),
    new RateLimiting(limit: $rateLimit > 0 ? $rateLimit : 120, window: 60, store: match (true) {
        $redisUrl !== '' => RedisRateLimitStore::class,
        $memory => InMemoryRateLimitStore::class,
        default => PdoRateLimitStore::class,
    }),
);

// Global middleware, outermost first (the framework renders errors around all of them).
$app->middleware(RequestId::class, JsonBodyParser::class);

// Attribute routes.
$app->controllers(
    EventController::class,
    HomeController::class,
    OrderController::class,
    PageController::class,
    TaskController::class,
    UserController::class,
);

if ($redisUrl !== '') {
    $app->extend(new Redis($redisUrl)); // ClientInterface, a PSR-16 CacheInterface and Queue; connects on first use
}

if ($rabbitUrl !== '') {
    $app->extend(new RabbitMq($rabbitUrl, maxAttempts: 5, backoffMs: 2_000)); // Jobs and Worker; connects on first use
}

// Side effects of a use case listen to its events; a class listener is built only when its event happens.
$app->extend($events = new Events());
$events->listen(UserRegistered::class, LogRegistration::class);
if ($rabbitUrl !== '') {
    // An accepted order is published to RabbitMQ's `plumber.events` exchange for the warehouse, invoicing and so on.
    $events->listen(OrderAccepted::class, EventPublisher::class);
}

// Signed webhooks (Standard Webhooks): POST /webhooks/inbound verifies them; with WEBHOOK_URL set, each new user is
// sent there as user.registered. WEBHOOK_SECRET is "whsec_" and base64 of 24 or more random bytes.
$webhookSecret = (string) getenv('WEBHOOK_SECRET');
if ($webhookSecret !== '') {
    $webhookUrl = (string) getenv('WEBHOOK_URL');
    $app->extend(new Webhooks(WebhookSecret::fromString($webhookSecret), $webhookUrl));
    if ($webhookUrl !== '') {
        $events->listen(UserRegistered::class, SendUserWebhook::class);
    }
}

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
// the group's errors as JSON:API error objects, or RFC 9457 problem details when the client asks for those. Every
// caller is rate limited (Throttle), and a POST or PATCH with an Idempotency-Key is safe to retry (Idempotent).
$app->group(
    '/v1',
    static function (Router $routes): void {
        $routes->controllers(UserResourceController::class);
    },
    middleware: [
        JsonApiMiddleware::class,
        Throttle::class, // by client address: counts the requests Authenticate rejects, too
        Authenticate::class,
        Throttle::class, // by API key
        new RequireScope(read: 'users:read', write: 'users:write'),
        Idempotent::class,
    ],
);

return $app;
