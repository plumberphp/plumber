<?php

declare(strict_types=1);

use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use App\User\Repository\PdoUserRepository;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

/**
 * The repository on a private in-memory SQLite database, so no server is needed. This pins the SQL and the mapping
 * of the database's errors, not MySQL itself: examples/app/database/001_users.sql is MySQL, so the table below is its
 * SQLite counterpart, and COLLATE NOCASE stands in for the case-insensitive utf8mb4_unicode_ci of the UNIQUE email.
 */
function examplePdoRepository(): PdoUserRepository
{
    $db = new Database(new Sqlite());
    $db->execute(
        <<<'SQL'
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                version INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT 'active'
            )
            SQL,
    )->expect('A new database accepts the table.');

    return new PdoUserRepository($db);
}

function examplePdoUser(string $name, string $email): NewUser
{
    return NewUser::fromInput(['name' => $name, 'email' => $email])->expect('A valid user.');
}

describe('PdoUserRepository', function (): void {
    it('stores a user and finds it again', function (): void {
        $repository = examplePdoRepository();
        $createdAt = new DateTimeImmutable('2026-01-02 03:04:05');

        $added = $repository->add(examplePdoUser('Ada', 'ada@example.com'), $createdAt)->expect('Free email.');
        $found = $repository->find(1)->expect('The user was stored.');

        expect($added)->toEqual(new User(1, 'Ada', 'ada@example.com', $createdAt));
        expect($found)->toEqual($added);
    });

    // The same POST /users answers 409 with either storage; the in-memory one is pinned by its own test.
    it('refuses an email that differs only in case, and stores nothing', function (): void {
        $repository = examplePdoRepository();
        $now = new DateTimeImmutable('2026-01-01');
        $repository->add(examplePdoUser('Ada', 'ada@example.com'), $now)->expect('Free email.');

        $result = $repository->add(examplePdoUser('Other Ada', 'ADA@Example.com'), $now);

        expect($result->isErr())->toBeTrue();
        expect($result->unwrapErr())->toEqual(new EmailTaken('ADA@Example.com'));
        expect($repository->page(0, 10))->toHaveCount(1);
    });

    it('pages by id: after the cursor, in ascending order, at most the limit', function (): void {
        $repository = examplePdoRepository();
        $now = new DateTimeImmutable('2026-01-01');
        foreach (['ada', 'bob', 'cyd', 'dee'] as $name) {
            $repository->add(examplePdoUser($name, "{$name}@example.com"), $now)->expect('Free email.');
        }

        $ids = static fn(int $after, int $limit): array => array_map(
            static fn(User $user): int => $user->id,
            $repository->page($after, $limit),
        );

        expect($ids(0, 10))->toBe([1, 2, 3, 4]);
        expect($ids(0, 2))->toBe([1, 2]);
        expect($ids(2, 2))->toBe([3, 4]);
        expect($ids(3, 10))->toBe([4]);
        expect($ids(4, 10))->toBe([]);
    });

    it('answers UserNotFound for an id that is not stored', function (): void {
        $repository = examplePdoRepository();

        $result = $repository->find(9);

        expect($result->isErr())->toBeTrue();
        expect($result->unwrapErr())->toEqual(new UserNotFound(9));
    });

    it('removes a user once, then answers UserNotFound', function (): void {
        $repository = examplePdoRepository();
        $now = new DateTimeImmutable('2026-01-01');
        $repository->add(examplePdoUser('Ada', 'ada@example.com'), $now)->expect('Free email.');

        $first = $repository->remove(1);
        $second = $repository->remove(1);

        expect($first->isOk())->toBeTrue();
        expect($second->isErr())->toBeTrue();
        expect($second->unwrapErr())->toEqual(new UserNotFound(1));
        expect($repository->find(1)->isErr())->toBeTrue();
    });
});
