<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Store;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;

/**
 * One worker's counters, for tests and USER_STORAGE=memory: with more workers, each one would allow the limit.
 */
final class InMemoryRateLimitStore implements RateLimitStore
{
    /** @var array<string, array{int, int}> bucket => [window start, hits] */
    private array $buckets = [];

    #[\Override]
    public function hit(string $bucket, int $windowStart, int $window): int
    {
        [$start, $hits] = $this->buckets[$bucket] ?? [$windowStart, 0];
        $hits = $start === $windowStart ? $hits + 1 : 1;
        $this->buckets[$bucket] = [$windowStart, $hits];

        return $hits;
    }
}
