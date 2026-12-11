<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Contract;

/**
 * Hit counters for fixed windows: one counter per bucket, reset when a new window starts.
 */
interface RateLimitStoreInterface
{
    /**
     * Counts one hit for the bucket in the window that started at $windowStart (a Unix time), and returns the
     * window's hits, this one included.
     */
    public function hit(string $bucket, int $windowStart): int;
}
