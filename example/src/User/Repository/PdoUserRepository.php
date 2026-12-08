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
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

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
                SELECT id, name, email, created_at
                FROM users
                WHERE id > :after
                ORDER BY id
                LIMIT :limit
                SQL,
            ['after' => $afterId, 'limit' => $limit],
        ));
    }

    #[\Override]
    #[\NoDiscard]
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT id, name, email, created_at
                    FROM users
                    WHERE id = :id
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
                    INSERT INTO users (name, email, created_at)
                    VALUES (:name, :email, :created_at)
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
            ->execute('DELETE FROM users WHERE id = :id', ['id' => $id])
            ->expect('Deleting a user cannot violate a constraint.');

        return $deleted > 0 ? ok(null) : err(new UserNotFound($id));
    }

    private static function hydrate(Row $row): User
    {
        return new User(
            $row->int('id'),
            $row->string('name'),
            $row->string('email'),
            new DateTimeImmutable($row->string('created_at')),
        );
    }
}
