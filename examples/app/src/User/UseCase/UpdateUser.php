<?php

declare(strict_types=1);

namespace App\User\UseCase;

use App\Shared\Error\InvalidInput;
use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use Plumber\Result\Result;

/**
 * Use case: change a user the caller has read. The changes are partial (a PATCH sends only what differs): the rest
 * comes from the user as read, the whole is validated again, and it is written only while the stored version is still
 * the one that was read, so a write that raced this one is refused instead of overwritten.
 */
final readonly class UpdateUser
{
    public function __construct(
        private UserRepositoryInterface $users,
    ) {}

    /**
     * @param array<array-key, mixed> $changes the attributes to change
     *
     * @return Result<User, InvalidInput|UserNotFound|VersionMismatch|EmailTaken>
     */
    #[\NoDiscard]
    public function __invoke(User $current, array $changes): Result
    {
        return NewUser::fromInput(['name' => $current->name, 'email' => $current->email, ...$changes])
            ->andThen(fn(NewUser $user): Result => $this->users->update($current->id, $current->version, $user));
    }
}
