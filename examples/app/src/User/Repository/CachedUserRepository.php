<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\Shared\Contract\ClockInterface;
use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserStatus;
use App\User\Error\UserNotFound;
use DateTimeImmutable;
use Override;
use Plumber\Result\Result;
use Psr\SimpleCache\CacheInterface;
use Throwable;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * Read-through cache around any UserRepositoryInterface, on a PSR-16 cache (Redis in production: it is shared by
 * every worker, so a write in one is seen by all).
 *
 * - find() is stale-while-error: an entry is fresh for $ttl seconds, then kept $stale more. A stale hit asks the
 *   repository again, and if that throws (database down) the stale user is served instead of a 500.
 * - A missing user is cached too, for $missingTtl: a client polling a deleted id doesn't reach the database.
 * - TTLs get +-10% jitter, so entries written together don't all expire together.
 * - Writes go to the repository first, then only invalidate (never write the result into the cache: a slower
 *   concurrent reader could overwrite it with older data). The version column keeps compare-and-set honest either
 *   way: a stale cached version only makes the client's next PATCH fail with 409, never overwrite.
 * - Pages are cached under a generation key; every write replaces the generation with a random one, which
 *   orphans all pages at once (they expire by TTL). No key scan, no lost update between two workers.
 * - The cache is an optimisation: when it throws (Redis down), the call goes straight to the repository.
 *
 * Not done on purpose: single-flight. PSR-16 has no atomic add, so after an expiry several workers may refill the
 * same key; use a Redis lock (SET NX) around the refill if the database can't take that.
 */
final readonly class CachedUserRepository implements UserRepositoryInterface
{
    private const string GENERATION = 'users.generation';

    public function __construct(
        private UserRepositoryInterface $inner,
        private CacheInterface $cache,
        private ClockInterface $clock,
        private int $ttl = 60,
        private int $stale = 600,
        private int $missingTtl = 10,
        private int $pageTtl = 30,
    ) {}

    #[Override]
    public function page(int $afterId, int $limit): array
    {
        return $this->pageCached(
            "after.{$afterId}.{$limit}",
            /** @return list<User> */ fn(): array => $this->inner->page($afterId, $limit),
        );
    }

    #[Override]
    public function pageBefore(int $beforeId, int $limit): array
    {
        return $this->pageCached(
            "before.{$beforeId}.{$limit}",
            /** @return list<User> */ fn(): array => $this->inner->pageBefore($beforeId, $limit),
        );
    }

    #[Override]
    public function find(int $id): Result
    {
        $key = "user.{$id}";
        $now = $this->clock->now()->getTimestamp();
        // @mago-expect analysis:mixed-assignment
        $entry = $this->read($key);
        $stale = null;

        if (is_array($entry) && isset($entry['fresh']) && is_int($entry['fresh']) && array_key_exists('user', $entry)) {
            $user = is_array($entry['user']) ? UserCodec::toUser($entry['user']) : null;
            $malformed = is_array($entry['user']) && $user === null;

            if (!$malformed && $entry['fresh'] > $now) {
                return $user === null ? err(new UserNotFound($id)) : ok($user);
            }

            $stale = $user;
        }

        try {
            $result = $this->inner->find($id);
        } catch (Throwable $e) {
            // Stale-if-error: an old user beats an error page while the database is away.
            return $stale === null ? throw $e : ok($stale);
        }

        $this->write(
            $key,
            [
                'user' => $result->isOk() ? UserCodec::toArray($result->unwrap()) : null,
                'fresh' => $now + $this->jitter($result->isOk() ? $this->ttl : $this->missingTtl),
            ],
            $result->isOk() ? $this->ttl + $this->stale : $this->missingTtl,
        );

        return $result;
    }

    #[Override]
    public function add(NewUser $user, DateTimeImmutable $createdAt): Result
    {
        $result = $this->inner->add($user, $createdAt);
        $this->invalidate($result->isOk() ? $result->unwrap()->id : null);

        return $result;
    }

    #[Override]
    public function remove(int $id): Result
    {
        $result = $this->inner->remove($id);
        $this->invalidate($id);

        return $result;
    }

    #[Override]
    public function update(int $id, int $version, NewUser $changes): Result
    {
        $result = $this->inner->update($id, $version, $changes);
        $this->invalidate($id);

        return $result;
    }

    #[Override]
    public function changeStatus(int $id, int $version, UserStatus $status): Result
    {
        $result = $this->inner->changeStatus($id, $version, $status);
        $this->invalidate($id);

        return $result;
    }

    /**
     * @param callable(): list<User> $load
     *
     * @return list<User>
     */
    private function pageCached(string $name, callable $load): array
    {
        // @mago-expect analysis:mixed-assignment
        $generation = $this->read(self::GENERATION);
        $key = 'page.' . (is_string($generation) ? $generation : '0') . '.' . $name;
        // @mago-expect analysis:mixed-assignment
        $cached = $this->read($key);

        $hit = is_array($cached) ? UserCodec::toUsers($cached) : null;
        if ($hit !== null) {
            return $hit;
        }

        $users = $load();
        $this->write($key, array_map(UserCodec::toArray(...), $users), $this->pageTtl);

        return $users;
    }

    private function invalidate(?int $id): void
    {
        try {
            $id === null || $this->cache->delete("user.{$id}");
            $this->cache->set(self::GENERATION, bin2hex(random_bytes(4)));
        } catch (Throwable) {
            // Redis down: nothing cached can be trusted to be read either, and entries expire by TTL.
        }
    }

    private function read(string $key): mixed
    {
        try {
            return $this->cache->get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function write(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->cache->set($key, $value, $ttl);
        } catch (Throwable) {
            // Not cached; the next call asks the repository again.
        }
    }

    private function jitter(int $seconds): int
    {
        return max(1, (int) round(($seconds * random_int(90, 110)) / 100));
    }
}
