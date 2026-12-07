<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use DateTimeImmutable;
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Error\ConstraintViolation;
use NandorDudas\Plumber\Database\Error\RowNotFound;
use NandorDudas\Plumber\Database\ValueObject\Row;
use NandorDudas\Result\Result;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

final readonly class PdoUserRepository implements UserRepositoryInterface
{
    private const string COLUMNS = 'id, name, email, created_at';

    public function __construct(
        private DatabaseInterface $db,
    ) {}

    #[\Override]
    public function page(int $afterId, int $limit): array
    {
        // $limit is an int, so inlining it is safe; LIMIT placeholders are driver-dependent.
        return array_map(
            self::hydrate(...),
            $this->db->fetchAll(
                'SELECT ' . self::COLUMNS . " FROM users WHERE id > ? ORDER BY id LIMIT {$limit}",
                [$afterId],
            ),
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id])
            ->map(self::hydrate(...))
            ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
    }

    #[\Override]
    #[\NoDiscard('a taken email would go unnoticed')]
    public function add(NewUser $user, DateTimeImmutable $createdAt): Result
    {
        return $this->db
            ->execute('INSERT INTO users (name, email, created_at) VALUES (?, ?, ?)', [
                $user->name,
                $user->email,
                $createdAt->format('Y-m-d H:i:s'),
            ])
            ->map(fn(): User => new User((int) $this->db->lastInsertId(), $user->name, $user->email, $createdAt))
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    #[\Override]
    #[\NoDiscard]
    public function remove(int $id): Result
    {
        // No foreign keys point at users, so a constraint violation here would be a defect.
        $deleted = $this->db
            ->execute('DELETE FROM users WHERE id = ?', [$id])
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
