<?php

declare(strict_types=1);

namespace App\User\Contract;

use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use DateTimeImmutable;
use NandorDudas\Result\Result;

/**
 * The application depends on this interface; bootstrap.php decides which implementation the
 * container injects (PDO in production, in-memory without a database).
 */
interface UserRepositoryInterface
{
    /**
     * Keyset pagination: users with an id above $afterId, in id order.
     *
     * @param positive-int $limit
     *
     * @return list<User>
     */
    public function page(int $afterId, int $limit): array;

    /**
     * @return Result<User, UserNotFound>
     */
    #[\NoDiscard]
    public function find(int $id): Result;

    /**
     * @return Result<User, EmailTaken>
     */
    #[\NoDiscard('a taken email would go unnoticed')]
    public function add(NewUser $user, DateTimeImmutable $createdAt): Result;

    /**
     * @return Result<null, UserNotFound>
     */
    #[\NoDiscard]
    public function remove(int $id): Result;
}
