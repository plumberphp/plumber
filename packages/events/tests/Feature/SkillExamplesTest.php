<?php

declare(strict_types=1);

namespace Plumber\Events\Tests\Feature\SkillExamples;

use InvalidArgumentException;
use Plumber\Result\Result;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Container\Exception\ContainerException;
use Plumber\Events\EventDispatcher;
use Plumber\Events\Events;
use Plumber\Events\ListenerProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use RuntimeException;

use function Plumber\Result\err;
use function Plumber\Result\ok;

// The samples of packages/events/skills/plumber-events/SKILL.md, with the answers it prints.
// Change a sample there and change it here.

final readonly class User
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
    ) {}
}

final readonly class InvalidInput {}

final readonly class EmailTaken {}

final readonly class NewUser
{
    public function __construct(
        public string $name,
        public string $email,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Result<self, InvalidInput>
     */
    public static function fromInput(array $input): Result
    {
        $name = $input['name'] ?? null;
        $email = $input['email'] ?? null;

        return is_string($name) && is_string($email) && $name !== '' && $email !== ''
            ? ok(new self($name, $email))
            : err(new InvalidInput());
    }
}

interface UserRepositoryInterface
{
    /** @return Result<User, EmailTaken> */
    public function add(NewUser $user): Result;
}

final class InMemoryUserRepository implements UserRepositoryInterface
{
    /** @var list<User> */
    private array $users = [];

    #[\Override]
    public function add(NewUser $user): Result
    {
        foreach ($this->users as $stored) {
            if ($stored->email === $user->email) {
                return err(new EmailTaken());
            }
        }

        $this->users[] = $stored = new User(count($this->users) + 1, $user->name, $user->email);

        return ok($stored);
    }
}

interface MailerInterface
{
    public function send(string $to, string $subject): void;
}

final class FakeMailer implements MailerInterface
{
    /** @var list<array{string, string}> */
    public array $sent = [];

    #[\Override]
    public function send(string $to, string $subject): void
    {
        $this->sent[] = [$to, $subject];
    }
}

final readonly class UserRegistered
{
    public function __construct(
        public int $id,
        public string $email,
    ) {}
}

final readonly class SendWelcomeEmail
{
    public function __construct(
        private MailerInterface $mailer,
    ) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->mailer->send($event->email, 'Welcome!');
    }
}

final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
        private EventDispatcherInterface $events,
    ) {}

    /** @return Result<User, EmailTaken> */
    public function __invoke(NewUser $user): Result
    {
        return $this->users->add($user)
            ->inspect(fn(User $user) => $this->events->dispatch(new UserRegistered($user->id, $user->email)));
    }
}

interface Auditable {}

final readonly class InvoicePaid implements Auditable {}

final class Quote implements StoppableEventInterface
{
    public int $cents = 100;

    public bool $stopped = false;

    #[\Override]
    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }
}

final readonly class NeedsKey
{
    public function __construct(
        private string $key,
    ) {}

    public function __invoke(UserRegistered $event): void
    {
        echo $this->key;
    }
}

/** SKILL.md, steps 1 and 2: bootstrap.php as the skill's sample builds it. */
function skillApp(): App
{
    $container = new Container();
    $container->set(
        UserRepositoryInterface::class,
        static fn(): UserRepositoryInterface => new InMemoryUserRepository(),
    );
    $container->set(MailerInterface::class, static fn(): MailerInterface => new FakeMailer());

    $app = new App($container);
    $app->extend($events = new Events());
    $events->listen(UserRegistered::class, SendWelcomeEmail::class);

    return $app;
}

describe('plumber-events skill: register, dispatch, test', function (): void {
    it('sends the welcome mail for a new user and announces nothing for a failed registration', function (): void {
        $app = skillApp();
        $mailer = new FakeMailer();
        $app->container->set(MailerInterface::class, static fn(): MailerInterface => $mailer);
        $register = $app->container->make(RegisterUser::class);

        $first = NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])->andThen($register);
        $taken = NewUser::fromInput(['name' => 'Ada 2', 'email' => 'ada@example.com'])->andThen($register);
        $invalid = NewUser::fromInput([])->andThen($register);

        expect($first->isOk())
            ->toBeTrue()
            ->and($taken->isErr())
            ->toBeTrue()
            ->and($invalid->isErr())
            ->toBeTrue()
            ->and($mailer->sent)
            ->toBe([['ada@example.com', 'Welcome!']]);
    });

    it('lets a test add a closure listener to the provider in the container', function (): void {
        $app = skillApp();

        $provider = $app->container->get(ListenerProviderInterface::class);
        assert($provider instanceof ListenerProvider);

        $seen = [];
        $provider->listen(UserRegistered::class, function (UserRegistered $e) use (&$seen): void {
            $seen[] = $e->id;
        });

        $register = $app->container->make(RegisterUser::class);
        (void) NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])->andThen($register);
        (void) NewUser::fromInput(['name' => 'Ada 2', 'email' => 'ada@example.com'])->andThen($register);

        expect($seen)->toBe([1]);
    });
});

describe('plumber-events skill: which listeners hear an event', function (): void {
    it('lets a listener registered for an interface hear the events implementing it', function (): void {
        $app = new App()->extend($events = new Events());
        $heard = [];
        $events->listen(Auditable::class, static function (Auditable $e) use (&$heard): void {
            $heard[] = $e::class;
        });

        $app->container->make(EventDispatcherInterface::class)->dispatch(new InvoicePaid());

        expect($heard)->toBe([InvoicePaid::class]);
    });

    it('ends the chain when a listener stops a stoppable event, and returns the event it was given', function (): void {
        $app = new App()->extend($events = new Events());
        $dispatcher = $app->container->make(EventDispatcherInterface::class);

        $events->listen(Quote::class, static function (Quote $q): void {
            $q->cents += 50;
        });
        $events->listen(Quote::class, static function (Quote $q): void {
            $q->stopped = true;
        });
        $events->listen(Quote::class, static function (Quote $q): void {
            $q->cents = 0;
        });

        $quote = $dispatcher->dispatch(new Quote());

        expect($quote->cents)->toBe(150);
    });

    it('refuses a listener that is not a callable, a class or a pair, and an unbuildable class only at dispatch', function (): void {
        $app = new App()->extend($events = new Events());

        expect(static fn() => $events->listen(UserRegistered::class, 'nofn'))
            ->toThrow(InvalidArgumentException::class)
            ->and(static fn() => $events->listen('Nope\\Missing', static fn() => null))
            ->toThrow(InvalidArgumentException::class);

        $events->listen(UserRegistered::class, NeedsKey::class);

        expect(static fn() => $app->container->make(EventDispatcherInterface::class)->dispatch(new UserRegistered(1, 'a@b.c')))
            ->toThrow(ContainerException::class);
    });
});

describe('plumber-events skill: when a listener fails', function (): void {
    it('lets the listener\'s exception out of dispatch() and skips the listeners after it', function (): void {
        $app = new App()->extend($events = new Events());
        $ran = [];
        $events->listen(UserRegistered::class, static function () use (&$ran): void {
            $ran[] = 'first';

            throw new RuntimeException('smtp down');
        });
        $events->listen(UserRegistered::class, static function () use (&$ran): void {
            $ran[] = 'second';
        });
        $dispatcher = $app->container->make(EventDispatcherInterface::class);

        expect(static fn() => $dispatcher->dispatch(new UserRegistered(7, 'a@b.c')))
            ->toThrow(RuntimeException::class, 'smtp down')
            ->and($ran)
            ->toBe(['first']);
    });
});

describe('plumber-events skill: other providers', function (): void {
    it('dispatches standalone with callables only', function (): void {
        $dispatcher = new EventDispatcher($provider = new ListenerProvider());
        $provider->listen(UserRegistered::class, static fn(UserRegistered $e) => print "registered {$e->id}\n");

        ob_start();
        $dispatcher->dispatch(new UserRegistered(3, 'a@b.c'));

        expect(ob_get_clean())
            ->toBe("registered 3\n")
            ->and(static fn() => $provider->listen(UserRegistered::class, SendWelcomeEmail::class))
            ->toThrow(InvalidArgumentException::class);
    });
});
