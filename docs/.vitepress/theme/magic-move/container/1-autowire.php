// Autowire | No bindings yet: a class builds itself from its constructor, until a parameter is an interface.
$container = new Container();
$app = new App($container); // router, logger and PSR-17 defaults
$app->extend(new Events()); // EventDispatcherInterface (plumberphp/events)

// RegisterUser(UserRepositoryInterface $users, ClockInterface $clock,
//     EventDispatcherInterface $events)
$register = $container->make(RegisterUser::class);
// ContainerException: Cannot autowire RegisterUser::__construct():
// parameter $users (UserRepositoryInterface) has no binding and is not
// instantiable.
