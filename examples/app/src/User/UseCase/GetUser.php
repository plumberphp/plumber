<?php

declare(strict_types=1);

namespace App\User\UseCase;

use App\User\Contract\UserRepositoryInterface;
use App\User\Entity\User;
use App\User\Error\UserNotFound;
use Plumber\Result\Result;

/**
 * Use case: one user by id.
 */
final readonly class GetUser
{
    public function __construct(
        private UserRepositoryInterface $users,
    ) {}

    /**
     * @return Result<User, UserNotFound>
     */
    #[\NoDiscard]
    public function __invoke(int $id): Result
    {
        return $this->users->find($id);
    }
}
