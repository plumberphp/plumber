<?php

declare(strict_types=1);

namespace App\User\UseCase;

use App\Shared\Contract\ClockInterface as Clock;
use App\User\Contract\UserRepositoryInterface as UserRepository;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Event\UserRegistered;
use Plumber\Result\Result;
use Psr\EventDispatcher\EventDispatcherInterface as Dispatcher;

/**
 * Use case: validate the input, store the user, then announce it (UserRegistered). Depends only on interfaces,
 * which the container resolves from the bindings in bootstrap.php.
 */
final readonly class RegisterUser
{
    public function __construct(
        private UserRepository $users,
        private Clock $clock,
        private Dispatcher $events,
    ) {}

    /** @return Result<User, EmailTaken> */
    #[\NoDiscard]
    public function __invoke(NewUser $user): Result
    {
        return $this->users->add($user, $this->clock->now())
            ->inspect(fn(User $user): object => $this->events->dispatch(new UserRegistered($user)));
    }
}
