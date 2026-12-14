<?php

declare(strict_types=1);

use App\Shared\Contract\ClockInterface as Clock;
use App\User\Contract\UserRepositoryInterface as UserRepository;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserStatus;
use App\User\Error\UserNotFound;
use App\User\Repository\{CachedUserRepository, InMemoryUserRepository};
use Plumber\Result\Result;
use Psr\SimpleCache\CacheInterface as Cache;

/**
 * Array-backed PSR-16 cache (TTL ignored: the repository checks freshness itself) that can be told to fail, and
 * a repository wrapper that counts reads and can be told to fail.
 */
final class CachedUserRepositoryTestCache implements Cache
{
    /** @var array<string, mixed> */
    public array $data = [];
    public bool $down = false;

    public function get(string $key, mixed $default = null): mixed
    {
        $this->down && throw new RuntimeException('redis down');

        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->down && throw new RuntimeException('redis down');
        $this->data[$key] = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true); // like Redis: through JSON

        return true;
    }

    public function delete(string $key): bool
    {
        $this->down && throw new RuntimeException('redis down');
        unset($this->data[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->data = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->data[$key]);
    }
}

final class CachedUserRepositoryTestSource implements UserRepository
{
    public int $reads = 0;
    public bool $down = false;

    public function __construct(
        public InMemoryUserRepository $real = new InMemoryUserRepository(),
    ) {}

    public function page(int $afterId, int $limit): array
    {
        $this->reads++;

        return $this->real->page($afterId, $limit);
    }

    public function pageBefore(int $beforeId, int $limit): array
    {
        $this->reads++;

        return $this->real->pageBefore($beforeId, $limit);
    }

    public function find(int $id): Result
    {
        $this->reads++;
        $this->down && throw new RuntimeException('database down');

        return $this->real->find($id);
    }

    public function add(NewUser $user, DateTimeImmutable $createdAt): Result
    {
        return $this->real->add($user, $createdAt);
    }

    public function remove(int $id): Result
    {
        return $this->real->remove($id);
    }

    public function update(int $id, int $version, NewUser $changes): Result
    {
        return $this->real->update($id, $version, $changes);
    }

    public function changeStatus(int $id, int $version, UserStatus $status): Result
    {
        return $this->real->changeStatus($id, $version, $status);
    }
}

/**
 * @return array{CachedUserRepository, CachedUserRepositoryTestSource, CachedUserRepositoryTestCache, ArrayObject<int, int>}
 */
function exampleCachedUsers(int $count = 1): array
{
    $source = new CachedUserRepositoryTestSource();
    $cache = new CachedUserRepositoryTestCache();
    $time = new ArrayObject([1_000_000]);
    $clock = new readonly class($time) implements Clock {
        /** @param ArrayObject<int, int> $time */
        public function __construct(
            private ArrayObject $time,
        ) {}

        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable()->setTimestamp($this->time[0]);
        }
    };

    for ($i = 1; $i <= $count; $i++) {
        $source
            ->add(NewUser::fromInput(['name' => "User {$i}", 'email' => "user{$i}@example.com"])->unwrap(), new DateTimeImmutable('2026-01-01'))
            ->expect('Free email.');
    }

    return [new CachedUserRepository($source, $cache, $clock, ttl: 60, stale: 600), $source, $cache, $time];
}

describe('CachedUserRepository', function (): void {
    it('reads the source once while the entry is fresh', function (): void {
        [$users, $source] = exampleCachedUsers();

        $first = $users->find(1)->unwrap();
        $second = $users->find(1)->unwrap();

        expect($second)->toEqual($first)
            ->and($source->reads)->toBe(1);
    });

    it('caches a missing user briefly', function (): void {
        [$users, $source, , $time] = exampleCachedUsers(0);

        expect($users->find(9)->unwrapErr())->toEqual(new UserNotFound(9))
            ->and($users->find(9)->unwrapErr())->toEqual(new UserNotFound(9))
            ->and($source->reads)->toBe(1);

        $time[0] += 15; // past the 10 s negative TTL, jitter included
        expect($users->find(9)->unwrapErr())->toEqual(new UserNotFound(9))
            ->and($source->reads)->toBe(2);
    });

    it('refreshes a stale entry and serves it when the source fails', function (): void {
        [$users, $source, , $time] = exampleCachedUsers();
        $users->find(1)->unwrap();

        $time[0] += 100; // fresh for 60 s (+-10%), kept 600 s more
        $source->real->changeStatus(1, 1, UserStatus::Suspended)->unwrap();
        expect($users->find(1)->unwrap()->status)->toBe(UserStatus::Suspended); // refreshed

        $time[0] += 100;
        $source->down = true;
        expect($users->find(1)->unwrap()->status)->toBe(UserStatus::Suspended); // stale-if-error
    });

    it('throws when the source fails and nothing is cached', function (): void {
        [$users, $source] = exampleCachedUsers();
        $source->down = true;

        $users->find(1);
    })->throws(RuntimeException::class, 'database down');

    it('invalidates on write: users and pages', function (): void {
        [$users, $source] = exampleCachedUsers(2);
        $users->find(1)->unwrap();
        expect($users->page(0, 10))->toHaveCount(2)
            ->and($users->page(0, 10))->toHaveCount(2);
        $readsBefore = $source->reads;

        $changes = NewUser::fromInput(['name' => 'Ada', 'email' => 'ada@example.com'])->unwrap();
        $users->update(1, 1, $changes)->unwrap();
        $users->add(NewUser::fromInput(['name' => 'Bob', 'email' => 'bob@example.com'])->unwrap(), new DateTimeImmutable())->unwrap();

        expect($users->find(1)->unwrap()->name)->toBe('Ada')
            ->and($users->page(0, 10))->toHaveCount(3)
            ->and($users->pageBefore(3, 10))->toHaveCount(2)
            ->and($source->reads)->toBeGreaterThan($readsBefore);

        $users->remove(1)->unwrap();
        expect($users->find(1)->unwrapErr())->toEqual(new UserNotFound(1));
        $users->changeStatus(2, 1, UserStatus::Closed)->unwrap();
        expect($users->find(2)->unwrap()->status)->toBe(UserStatus::Closed);
    });

    it('survives a cache outage by asking the source', function (): void {
        [$users, $source, $cache] = exampleCachedUsers();
        $cache->down = true;

        expect($users->find(1)->unwrap())->toBeInstanceOf(User::class)
            ->and($users->page(0, 10))->toHaveCount(1)
            ->and($users->remove(1)->isOk())->toBeTrue()
            ->and($source->reads)->toBe(2);
    });

    it('treats a malformed entry as a miss', function (): void {
        [$users, $source, $cache] = exampleCachedUsers();
        $cache->data['user.1'] = ['user' => ['id' => 'x'], 'fresh' => 9_999_999];
        $cache->data['page.0.after.0.10'] = [['id' => 'x']];

        expect($users->find(1)->unwrap()->id)->toBe(1)
            ->and($users->page(0, 10))->toHaveCount(1)
            ->and($source->reads)->toBe(2);
    });
});
