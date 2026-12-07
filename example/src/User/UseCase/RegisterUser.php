<?php

declare(strict_types=1);

namespace App\User\UseCase;

use App\Shared\Contract\ClockInterface;
use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\InvalidInput;
use NandorDudas\Result\Result;

/**
 * Use case: validate the input, then store the user. Depends only on interfaces, which the
 * container resolves from the bindings in bootstrap.php.
 */
final readonly class RegisterUser
{
    public function __construct(
        private UserRepositoryInterface $users,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Result<User, InvalidInput|EmailTaken>
     */
    #[\NoDiscard]
    public function __invoke(array $input): Result
    {
        return NewUser::fromInput($input)->andThen(fn(NewUser $user): Result => $this->users->add(
            $user,
            $this->clock->now(),
        ));
    }
}
