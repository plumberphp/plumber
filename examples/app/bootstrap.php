<?php

declare(strict_types=1);

use App\Extension\ApiAuth\ApiAuth;
use App\Extension\ApiAuth\Middleware\{Authenticate, RequireScope};
use App\Extension\ApiAuth\ValueObject\ApiKeys;
use App\Extension\Health\Check\DatabaseCheck;
use App\Extension\Health\Health;
use App\Extension\Idempotency\Idempotency;
use App\Extension\Idempotency\Middleware\Idempotent;
use App\Extension\Idempotency\Store\{InMemoryIdempotencyStore, PdoIdempotencyStore};
use App\Extension\RateLimit\Middleware\Throttle;
use App\Extension\RateLimit\RateLimiting;
use App\Extension\RateLimit\Store\{InMemoryRateLimitStore, PdoRateLimitStore, RedisRateLimitStore};
use App\Extension\Tracing\Tracing;
use App\Extension\Webhooks\Store\{InMemorySeenSet, PdoSeenSet, RedisSeenSet};
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use App\Extension\Webhooks\Webhooks;
use App\Generated\User;
use App\Http\Controller\{
    EventController,
    HomeController,
    ImageController,
    OrderController,
    PageController,
    TaskController,
    UserController,
    UserResourceController
};
use App\Http\Middleware\{Cors, RequestId, RequireApiKey, ResetDatabase, VerifyOrderSignature};
use App\JsonApi\JsonApiMiddleware;
use App\Order\Contract\{OrderIntakeInterface as OrderIntake, OrderRepositoryInterface as OrderRepository};
use App\Order\Enum\Marketplace;
use App\Order\Event\OrderAccepted;
use App\Order\Intake\{InlineOrderIntake, QueuedOrderIntake};
use App\Order\Repository\{InMemoryOrderRepository, RedisOrderRepository};
use App\Shared\Contract\ClockInterface as Clock;
use App\Shared\SystemClock;
use App\Task\Contract\TaskRepositoryInterface as TaskRepository;
use App\Task\Repository\PdoTaskRepository;
use App\User\Contract\UserRepositoryInterface as UserRepository;
use App\User\Event\UserRegistered;
use App\User\Listener\{LogRegistration, SendUserWebhook};
use App\User\Repository\{CachedUserRepository, InMemoryUserRepository, PdoUserRepository};
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Events\Events;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\RabbitMq\{EventPublisher, RabbitMq};
use Plumber\Redis\Redis;
use Plumber\Routing\Router;
use Plumber\ValueObject\RetryPolicy;
use Predis\ClientInterface as Client;
use Psr\Http\Message\ResponseFactoryInterface as ResponseFactory;
use Psr\SimpleCache\CacheInterface as Cache;

require __DIR__ . '/vendor/autoload.php';

// Composition root: the only place that knows concrete classes. Everything else asks for
// interfaces (UserRepository, Clock, DatabaseInterface, RouterInterface, PSR-3/PSR-17) and the
// container injects what is bound here. Runs once per worker in worker mode.
$container = new Container();
// USER_STORAGE=memory (tests, a quick try) keeps everything in the worker; anything else needs the database.
$memory = getenv('USER_STORAGE') === 'memory';

// A missing or unusable DB_* variable throws when the database is first asked for, naming it.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(MySql::fromEnvironment()));
$container->set(Clock::class, static fn(): Clock => new SystemClock());
// REDIS_URL (redis://redis:6379/0) moves the shared state, here the user cache, the rate limit counters and the
// orders, from the worker's memory or the database to Redis. RABBITMQ_URL (amqp://user:pass@rabbitmq:5672) moves order
// intake off the request path: the webhook queues it and bin/queue-worker.php processes it. Both are optional.
$redisUrl = (string) getenv('REDIS_URL');
$rabbitUrl = (string) getenv('RABBITMQ_URL');
$container->set(UserRepository::class, static function (Container $c) use ($memory, $redisUrl): UserRepository {
    $users = $memory ? new InMemoryUserRepository() : $c->make(PdoUserRepository::class); // autowired: DatabaseInterface comes from the binding above

    // With Redis, reads go through its PSR-16 cache (stale-if-error, see CachedUserRepository).
    return $redisUrl === '' ? $users : new CachedUserRepository($users, $c->make(Cache::class), $c->make(Clock::class));
});
// Tasks need the database: the realtime feed is shared by every worker, so there is no in-memory variant.
$container->set(TaskRepository::class, static fn(Container $c): TaskRepository => $c->make(PdoTaskRepository::class));
$container->set(OrderRepository::class, static fn(Container $c): OrderRepository => $redisUrl !== ''
    ? new RedisOrderRepository($c->make(Client::class))
    : $c->make(InMemoryOrderRepository::class));
$container->set(OrderIntake::class, static fn(Container $c): OrderIntake => $rabbitUrl !== ''
    ? $c->make(QueuedOrderIntake::class)
    : $c->make(InlineOrderIntake::class));
// Each marketplace signs its order webhooks with a secret of its own: WOOCOMMERCE_WEBHOOK_SECRET, TEMU_WEBHOOK_SECRET,
// KAUFLAND_WEBHOOK_SECRET. A marketplace without one can't send orders (VerifyOrderSignature answers 401).
$orderSecrets = [];
foreach (Marketplace::cases() as $marketplace) {
    $orderSecrets[$marketplace->value] = (string) getenv(strtoupper($marketplace->value) . '_WEBHOOK_SECRET');
}
$container->set(
    VerifyOrderSignature::class,
    static fn(): VerifyOrderSignature => new VerifyOrderSignature($orderSecrets),
);
// Configuration can't be autowired, so this middleware and this controller get explicit factories. UPLOAD_DIR is where
// uploaded images go: outside the web root, on a disk that keeps them. Unset, POST /images fails, naming it.
$container->set(RequireApiKey::class, static fn(): RequireApiKey => new RequireApiKey((string) getenv('API_KEY')));
$uploads = (string) getenv('UPLOAD_DIR');
$container->set(
    ImageController::class,
    static fn(Container $c): ImageController => new ImageController(
        $uploads !== '' ? $uploads : throw new RuntimeException('Set UPLOAD_DIR to a directory for uploaded images.'),
        $c->make(Responder::class),
    ),
);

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

// #region extensions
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
// #endregion extensions

// CORS_ORIGINS lists the browser origins allowed to read responses (comma separated); unset, no CORS headers are sent.
// #region cors
$origins = array_values(array_filter(array_map(trim(...), explode(',', (string) getenv('CORS_ORIGINS')))));
if ($origins !== []) {
    $container->set(Cors::class, static fn(Container $c): Cors => new Cors($origins, $c->make(ResponseFactory::class)));
    $app->outerMiddleware(Cors::class); // outside the error handling: an error response carries the headers too
}
// #endregion cors

// Global middleware, outermost first (the framework renders errors around all of them). With the database in use,
// ResetDatabase comes first, so it also runs when a later one throws: a worker's next request gets a clean session.
if (!$memory) {
    $app->middleware(ResetDatabase::class);
}
$app->middleware(RequestId::class, JsonBodyParser::class);

// Attribute routes.
$app->controllers(
    EventController::class,
    HomeController::class,
    ImageController::class,
    OrderController::class,
    PageController::class,
    TaskController::class,
    UserController::class,
);

// #region queues
if ($redisUrl !== '') {
    $app->extend(new Redis($redisUrl)); // Client, a PSR-16 Cache and Queue; connects on first use
}

if ($rabbitUrl !== '') {
    // Jobs and Worker; connects on first use. A job that throws runs 5 times in all, 2 s, 4 s, 8 s, 16 s apart.
    $app->extend(new RabbitMq($rabbitUrl, new RetryPolicy(maxAttempts: 5, backoffMs: 2_000)));
}
// #endregion queues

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
    $app->extend(new Webhooks(WebhookSecret::fromString($webhookSecret), $webhookUrl, seen: match (true) {
        $redisUrl !== '' => RedisSeenSet::class,
        $memory => InMemorySeenSet::class,
        default => PdoSeenSet::class,
    }));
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
// #region v1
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
// #endregion v1

return $app;
