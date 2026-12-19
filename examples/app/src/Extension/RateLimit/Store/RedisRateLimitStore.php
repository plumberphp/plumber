<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Store;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use Override;
use Predis\ClientInterface as Redis;

/**
 * The counter in Redis: shared by every worker and container, atomic, and the key expires on its own, so there is no
 * table to prune. The expiry, twice the window Throttle passes in, is renewed on every hit, so a counter lasts until
 * its window ends, and one nobody hits any more ends on its own.
 */
final readonly class RedisRateLimitStore implements RateLimitStore
{
    public function __construct(
        private Redis $redis,
        private string $prefix = 'example:ratelimit:',
    ) {}

    #[Override]
    public function hit(string $bucket, int $windowStart, int $window): int
    {
        $key = "{$this->prefix}{$bucket}:{$windowStart}";
        $hits = $this->redis->incr($key);
        $this->redis->expire($key, $window * 2);

        return $hits;
    }
}
