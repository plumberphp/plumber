<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Contract;

/**
 * Hit counters for fixed windows: one counter per bucket, reset when a new window starts.
 */
interface RateLimitStoreInterface
{
    /**
     * Counts one hit for the bucket in the window that started at $windowStart (a Unix time) and lasts $window
     * seconds, and returns the window's hits, this one included. A store that expires counters keeps each one at
     * least until its window ends.
     */
    public function hit(string $bucket, int $windowStart, int $window): int;
}
