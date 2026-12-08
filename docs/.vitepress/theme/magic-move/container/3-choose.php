// Choose at boot | One binding, two implementations: the environment picks, make() autowires the PDO one.
$container = new Container();
$app = new App($container); // router, logger and PSR-17 defaults
$app->extend(new Events()); // EventDispatcherInterface, plumberphp/events

$container->set(ClockInterface::class,
    static fn(): ClockInterface => new SystemClock());
$container->set(DatabaseInterface::class,
    static fn(): DatabaseInterface => new Database(new Sqlite('app.db')));
$container->set(UserRepositoryInterface::class,
    static fn(Container $c): UserRepositoryInterface =>
        match (getenv('USER_STORAGE')) {
            'memory' => new InMemoryUserRepository(),
            // autowired: PdoUserRepository(DatabaseInterface $db)
            default => $c->make(PdoUserRepository::class),
        });
