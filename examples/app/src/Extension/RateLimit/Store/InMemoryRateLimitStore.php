<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Store;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use Countable;

/**
 * One worker's counters, for tests and USER_STORAGE=memory: with more workers, each one would allow the limit. When
 * a new window begins, the counters of the windows that have ended are dropped, so it holds only the callers of the
 * current ones.
 */
final class InMemoryRateLimitStore implements RateLimitStore, Countable
{
    /** @var array<string, array{int, int, int}> bucket => [window start, hits, window end] */
    private array $buckets = [];

    /** The latest window start the ended counters were dropped at. */
    private int $sweptAt = PHP_INT_MIN;

    #[\Override]
    public function hit(string $bucket, int $windowStart, int $window): int
    {
        if ($windowStart > $this->sweptAt) {
            $this->sweptAt = $windowStart;
            $this->buckets = array_filter(
                $this->buckets,
                /** @param array{int, int, int} $b */
                static fn(array $b): bool => $b[2] > $windowStart,
            );
        }

        [$start, $hits] = $this->buckets[$bucket] ?? [$windowStart, 0];
        $hits = $start === $windowStart ? $hits + 1 : 1;
        $this->buckets[$bucket] = [$windowStart, $hits, $windowStart + $window];

        return $hits;
    }

    /** The counters it holds. */
    #[\Override]
    public function count(): int
    {
        return count($this->buckets);
    }
}
