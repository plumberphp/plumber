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
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

final readonly class PdoUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private DatabaseInterface $db,
    ) {}

    #[\Override]
    public function page(int $afterId, int $limit): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  name,
                  email,
                  created_at,
                  version,
                  status
                FROM
                  users
                WHERE 1=1
                  AND id > :after
                ORDER BY
                  id
                LIMIT
                  :limit
                SQL,
            ['after' => $afterId, 'limit' => $limit],
        ));
    }

    #[\Override]
    public function pageBefore(int $beforeId, int $limit): array
    {
        // The rows next to the cursor come first in descending order; flipped back to id order for the page.
        return array_reverse(array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  name,
                  email,
                  created_at,
                  version,
                  status
                FROM
                  users
                WHERE 1=1
                  AND id < :before
                ORDER BY
                  id DESC
                LIMIT
                  :limit
                SQL,
            ['before' => $beforeId, 'limit' => $limit],
        )));
    }

    #[\Override]
    #[\NoDiscard]
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      id,
                      name,
                      email,
                      created_at,
                      version,
                      status
                    FROM
                      users
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => $id],
            )
            ->map(self::hydrate(...))
            ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
    }

    #[\Override]
    #[\NoDiscard('a taken email would go unnoticed')]
    public function add(NewUser $user, DateTimeImmutable $createdAt): Result
    {
        return $this->db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      users (name, email, created_at)
                    VALUES
                      (:name, :email, :created_at)
                    SQL,
                [
                    'name' => $user->name,
                    'email' => $user->email,
                    'created_at' => $createdAt->format('Y-m-d H:i:s'),
                ],
            )
            ->map(fn(): User => new User((int) $this->db->lastInsertId(), $user->name, $user->email, $createdAt))
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    #[\Override]
    #[\NoDiscard]
    public function remove(int $id): Result
    {
        // No foreign keys point at users, so a constraint violation here would be a defect.
        $deleted = $this->db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      users
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => $id],
            )
            ->expect('Deleting a user cannot violate a constraint.');

        return $deleted > 0 ? ok(null) : err(new UserNotFound($id));
    }

    #[\Override]
    #[\NoDiscard('a stale or conflicting write would go unnoticed')]
    public function update(int $id, int $version, NewUser $changes): Result
    {
        // One statement checks the version and writes: no read-then-write race between two workers.
        return $this->db
            ->execute(
                <<<'SQL'
                    UPDATE
                      users
                    SET
                      name = :name,
                      email = :email,
                      version = version + 1
                    WHERE 1=1
                      AND id = :id
                      AND version = :version
                    SQL,
                ['id' => $id, 'version' => $version, 'name' => $changes->name, 'email' => $changes->email],
            )
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($changes->email))
            // Read back either way: the new version on success, or which of the two failures it was (the user is
            // gone: UserNotFound; its version moved on: VersionMismatch). The bump always changes the row, so
            // MySQL's affected-row count is 1 even when name and email stay the same.
            ->andThen(fn(int $changed): Result => $this->find($id)->andThen(static fn(User $user): Result => $changed
                === 1
                    ? ok($user)
                    : err(new VersionMismatch($id, $user->version))));
    }

    #[\Override]
    #[\NoDiscard('a stale write would go unnoticed')]
    public function changeStatus(int $id, int $version, UserStatus $status): Result
    {
        $changed = $this->db
            ->execute(
                <<<'SQL'
                    UPDATE
                      users
                    SET
                      status = :status,
                      version = version + 1
                    WHERE 1=1
                      AND id = :id
                      AND version = :version
                    SQL,
                ['id' => $id, 'version' => $version, 'status' => $status],
            )
            ->expect('A status change violates no constraint.');

        return $this->find($id)->andThen(static fn(User $user): Result => $changed === 1
            ? ok($user)
            : err(new VersionMismatch($id, $user->version)));
    }

    private static function hydrate(Row $row): User
    {
        return new User(
            $row->int('id'),
            $row->string('name'),
            $row->string('email'),
            new DateTimeImmutable($row->string('created_at')),
            $row->int('version'),
            $row->enum('status', UserStatus::class),
        );
    }
}
