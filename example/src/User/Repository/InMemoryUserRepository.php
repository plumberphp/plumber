<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use DateTimeImmutable;
use NandorDudas\Result\Result;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * A drop-in UserRepositoryInterface without a database (USER_STORAGE=memory). Its state lives as long
 * as the container's shared instance: one request in classic mode, the worker's lifetime in
 * worker mode, and it is never shared between worker threads.
 */
final class InMemoryUserRepository implements UserRepositoryInterface
{
    /** @var array<int, User> */
    private array $users = [];

    private int $nextId = 1;

    #[\Override]
    public function page(int $afterId, int $limit): array
    {
        return array_slice(
            array_values(array_filter($this->users, static fn(User $user): bool => $user->id > $afterId)),
            offset: 0,
            length: $limit,
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function find(int $id): Result
    {
        return array_key_exists($id, $this->users) ? ok($this->users[$id]) : err(new UserNotFound($id));
    }

    #[\Override]
    #[\NoDiscard('a taken email would go unnoticed')]
    public function add(NewUser $user, DateTimeImmutable $createdAt): Result
    {
        // Like the SQL repository's UNIQUE column (utf8mb4_unicode_ci): a@x.com and A@x.com are one address.
        // NewUser only lets ASCII emails through, so strcasecmp() folds exactly what the collation does.
        if (array_any(
            $this->users,
            static fn(User $existing): bool => strcasecmp($existing->email, $user->email) === 0,
        )) {
            return err(new EmailTaken($user->email));
        }

        $created = new User($this->nextId++, $user->name, $user->email, $createdAt);
        $this->users[$created->id] = $created;

        return ok($created);
    }

    #[\Override]
    #[\NoDiscard]
    public function remove(int $id): Result
    {
        if (!array_key_exists($id, $this->users)) {
            return err(new UserNotFound($id));
        }

        unset($this->users[$id]);

        return ok(null);
    }
}
