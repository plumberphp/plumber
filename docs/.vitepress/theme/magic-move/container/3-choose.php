// Choose at boot | One binding, two implementations: the environment picks, make() autowires the PDO one.
$container = new Container();
$container->set(ClockInterface::class,
    static fn(): ClockInterface => new SystemClock());
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(Sqlite::fromEnvironment()));
$container->set(UserRepositoryInterface::class,
    static fn(Container $c): UserRepositoryInterface =>
        match (getenv('USER_STORAGE')) {
            'memory' => new InMemoryUserRepository(),
            // autowired: PdoUserRepository(DatabaseInterface $db)
            default => $c->make(PdoUserRepository::class),
        });

$app = new App($container); // router, logger and PSR-17 defaults
$app->extend(new Events() // the container builds the listener on dispatch
    ->listen(UserRegistered::class, LogRegistration::class));
