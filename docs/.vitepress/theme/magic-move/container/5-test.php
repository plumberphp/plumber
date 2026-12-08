// In a test | The same bootstrap, two bindings replaced: the latest registration wins, and the database is never opened.
$app = require __DIR__ . '/../bootstrap.php';

// Replaced before anything was built: nothing connects.
$app->container->instance(UserRepositoryInterface::class,
    new InMemoryUserRepository());
$app->container->instance(ClockInterface::class,
    new class implements ClockInterface {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-01-01 12:00:00');
        }
    });

$response = $app->handle($request); // 201, created_at 2026-01-01T12:00
