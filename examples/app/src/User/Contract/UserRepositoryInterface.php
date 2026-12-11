<?php

declare(strict_types=1);

namespace App\User\Contract;

use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserStatus;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use DateTimeImmutable;
use Plumber\Result\Result;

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
     * Keyset pagination backwards: the $limit users right before $beforeId, still in id order.
     *
     * @param positive-int $limit
     *
     * @return list<User>
     */
    public function pageBefore(int $beforeId, int $limit): array;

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

    /**
     * Compare-and-set: replaces name and email only while the stored version is still $version, and raises it.
     *
     * @return Result<User, UserNotFound|VersionMismatch|EmailTaken>
     */
    #[\NoDiscard('a stale or conflicting write would go unnoticed')]
    public function update(int $id, int $version, NewUser $changes): Result;

    /**
     * Compare-and-set, like update(): sets the status only while the stored version is still $version, and raises
     * it. UserLifecycle decides which status may follow which; this only writes.
     *
     * @return Result<User, UserNotFound|VersionMismatch>
     */
    #[\NoDiscard('a stale write would go unnoticed')]
    public function changeStatus(int $id, int $version, UserStatus $status): Result;
}
