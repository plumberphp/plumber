<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserStatus;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use DateTimeImmutable;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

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
    public function pageBefore(int $beforeId, int $limit): array
    {
        $before = array_values(array_filter($this->users, static fn(User $user): bool => $user->id < $beforeId));

        return array_slice($before, offset: max(0, count($before) - $limit));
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
        if ($this->emailTaken($user->email)) {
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

    #[\Override]
    #[\NoDiscard('a stale or conflicting write would go unnoticed')]
    public function update(int $id, int $version, NewUser $changes): Result
    {
        $current = $this->users[$id] ?? null;
        if ($current === null) {
            return err(new UserNotFound($id));
        }

        if ($current->version !== $version) {
            return err(new VersionMismatch($id, $current->version));
        }

        if ($this->emailTaken($changes->email, except: $id)) {
            return err(new EmailTaken($changes->email));
        }

        $updated = new User($id, $changes->name, $changes->email, $current->createdAt, $version + 1, $current->status);
        $this->users[$id] = $updated;

        return ok($updated);
    }

    // Like the SQL repository's UNIQUE column (utf8mb4_unicode_ci): a@x.com and A@x.com are one address.
    // NewUser only lets ASCII emails through, so strcasecmp() folds exactly what the collation does.
    private function emailTaken(string $email, ?int $except = null): bool
    {
        return array_any(
            $this->users,
            static fn(User $user): bool => $user->id !== $except && strcasecmp($user->email, $email) === 0,
        );
    }

    #[\Override]
    #[\NoDiscard('a stale write would go unnoticed')]
    public function changeStatus(int $id, int $version, UserStatus $status): Result
    {
        $current = $this->users[$id] ?? null;
        if ($current === null) {
            return err(new UserNotFound($id));
        }

        if ($current->version !== $version) {
            return err(new VersionMismatch($id, $current->version));
        }

        $updated = new User($id, $current->name, $current->email, $current->createdAt, $version + 1, $status);
        $this->users[$id] = $updated;

        return ok($updated);
    }
}
