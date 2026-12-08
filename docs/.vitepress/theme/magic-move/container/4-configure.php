// Configuration | A string can't be autowired: the class that needs one gets a factory of its own.
$container = new Container();
$app = new App($container); // router, logger, PSR-17 and PSR-14 defaults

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

// RequireApiKey(string $apiKey): the key from the environment.
$container->set(RequireApiKey::class,
    static fn(): RequireApiKey => new RequireApiKey(getenv('API_KEY') ?: ''));
