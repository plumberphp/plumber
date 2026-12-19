// Events | Side effects are events: the use case dispatches UserRegistered, and a listener class the container builds on dispatch reacts.
final readonly class RegisterUser
{
    public function __construct(
        private UserRepository $users,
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

$app->extend(new Events() // plumberphp/events
    ->listen(UserRegistered::class, SendWelcomeEmail::class));
