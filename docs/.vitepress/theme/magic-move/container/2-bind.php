// Bind | set() names the class behind an interface; it is built once, on the first get().
$container = new Container();
$app = new App($container); // router, logger and PSR-17 defaults
$app->extend(new Events()); // EventDispatcherInterface, plumberphp/events

$container->set(ClockInterface::class,
    static fn(): ClockInterface => new SystemClock());
$container->set(UserRepositoryInterface::class,
    static fn(): UserRepositoryInterface => new InMemoryUserRepository());

// RegisterUser(UserRepositoryInterface $users, ClockInterface $clock,
//     EventDispatcherInterface $events)
// Built fresh on every make(); the clock and repository are shared.
$register = $container->make(RegisterUser::class);
