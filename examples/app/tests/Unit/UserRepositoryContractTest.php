<?php

declare(strict_types=1);

use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserStatus;
use App\User\Error\EmailTaken;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use App\User\Repository\InMemoryUserRepository;
use App\User\Repository\PdoUserRepository;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

/**
 * What /v1/users relies on, pinned for both implementations: paging in both directions and the compare-and-set
 * update. The PDO one runs on SQLite, like PdoUserRepositoryTest.
 */
function exampleRepositoryWithUsers(Closure $make, int $count): UserRepositoryInterface
{
    /** @var UserRepositoryInterface $repository */
    $repository = $make();
    for ($i = 1; $i <= $count; $i++) {
        $repository
            ->add(NewUser::fromInput(['name' => "User {$i}", 'email' => "user{$i}@example.com"])->unwrap(), new DateTimeImmutable('2026-01-01'))
            ->expect('Free email.');
    }

    return $repository;
}

dataset('repositories', [
    'in memory' => [static fn(): UserRepositoryInterface => new InMemoryUserRepository()],
    'pdo (sqlite)' => [static function (): UserRepositoryInterface {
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
    }],
]);

describe('UserRepositoryInterface', function (): void {
    it('pages forwards and backwards, always in id order', function (Closure $make): void {
        $repository = exampleRepositoryWithUsers($make, 5);
        $ids = static fn(array $users): array => array_map(static fn(User $user): int => $user->id, $users);

        expect($ids($repository->page(0, 2)))->toBe([1, 2])
            ->and($ids($repository->page(2, 2)))->toBe([3, 4])
            ->and($ids($repository->page(4, 2)))->toBe([5])
            ->and($ids($repository->pageBefore(5, 2)))->toBe([3, 4])
            ->and($ids($repository->pageBefore(2, 2)))->toBe([1])
            ->and($ids($repository->pageBefore(1, 2)))->toBe([]);
    })->with('repositories');

    it('updates from the current version and raises it', function (Closure $make): void {
        $repository = exampleRepositoryWithUsers($make, 1);
        $changes = NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])->unwrap();

        $updated = $repository->update(1, 1, $changes)->expect('Version 1 is current.');

        expect([$updated->name, $updated->email, $updated->version])->toBe(['Ada', 'ada@example.com', 2])
            ->and($repository->find(1)->unwrap()->version)->toBe(2);
    })->with('repositories');

    it('refuses a stale version, a missing user and a taken email, and changes nothing', function (Closure $make): void {
        $repository = exampleRepositoryWithUsers($make, 2);
        $changes = NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])->unwrap();
        $taken = NewUser::fromInput(['name' => 'Ada', 'email' => 'USER2@example.com'])->unwrap();

        expect($repository->update(1, 7, $changes)->unwrapErr())->toEqual(new VersionMismatch(1, 1))
            ->and($repository->update(99, 1, $changes)->unwrapErr())->toEqual(new UserNotFound(99))
            ->and($repository->update(1, 1, $taken)->unwrapErr())->toEqual(new EmailTaken('USER2@example.com'))
            ->and($repository->find(1)->unwrap()->version)->toBe(1);
    })->with('repositories');

    it('changes the status from the current version only', function (Closure $make): void {
        $repository = exampleRepositoryWithUsers($make, 1);

        $suspended = $repository->changeStatus(1, 1, UserStatus::Suspended)->expect('Version 1 is current.');

        expect([$suspended->status, $suspended->version])->toBe([UserStatus::Suspended, 2])
            ->and($repository->find(1)->unwrap()->status)->toBe(UserStatus::Suspended)
            ->and($repository->changeStatus(1, 1, UserStatus::Closed)->unwrapErr())->toEqual(new VersionMismatch(1, 2))
            ->and($repository->changeStatus(99, 1, UserStatus::Closed)->unwrapErr())->toEqual(new UserNotFound(99));
    })->with('repositories');
});
