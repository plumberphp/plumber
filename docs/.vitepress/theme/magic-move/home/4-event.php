// Events | Side effects are events: the use case dispatches UserRegistered, and a listener the container builds on demand reacts.
final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {}

    public function __invoke(NewUser $user): Result
    {
        return $this->users
            ->add($user, $this->clock->now())
            ->inspect(fn(User $u): object =>
                $this->events->dispatch(new UserRegistered($u)));
    }
}

$app->extend($events = new Events()); // plumberphp/events
$events->listen(UserRegistered::class, SendWelcomeEmail::class);
