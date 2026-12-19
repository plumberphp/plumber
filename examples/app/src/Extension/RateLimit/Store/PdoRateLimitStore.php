<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Store;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use Plumber\Database\Contract\DatabaseInterface as Database;

/**
 * Counters in the rate_limits table (database/004_api_patterns.sql), shared by every worker. Portable SQL, one row
 * per bucket: the UPDATE counts the hit atomically, and starts the count again when the window has moved on.
 */
final readonly class PdoRateLimitStore implements RateLimitStore
{
    public function __construct(
        private Database $db,
    ) {}

    #[\Override]
    public function hit(string $bucket, int $windowStart, int $window): int
    {
        if (!$this->increment($bucket, $windowStart)) {
            $inserted = $this->db->execute(
                <<<'SQL'
                    INSERT INTO
                      rate_limits (bucket, window_start, hits)
                    VALUES
                      (:bucket, :start, 1)
                    SQL,
                [
                    'bucket' => $bucket,
                    'start' => $windowStart,
                ],
            );
            if ($inserted->isOk()) {
                return 1;
            }

            // Another worker inserted the row between the two statements: count on it.
            $this->increment($bucket, $windowStart);
        }

        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      hits
                    FROM
                      rate_limits
                    WHERE 1=1
                      AND bucket = :bucket
                    SQL,
                ['bucket' => $bucket],
            )
            ->expect('The row was just written.')
            ->int('hits');
    }

    private function increment(string $bucket, int $windowStart): bool
    {
        // hits is assigned first: MySQL evaluates SET left to right, so the CASE still sees the old window_start.
        // Each placeholder appears once: native MySQL prepares refuse a repeated name.
        $matched = $this->db
            ->execute(
                <<<'SQL'
                    UPDATE
                      rate_limits
                    SET
                      hits = CASE WHEN window_start = :window THEN hits + 1 ELSE 1 END,
                      window_start = :start
                    WHERE 1=1
                      AND bucket = :bucket
                    SQL,
                ['bucket' => $bucket, 'window' => $windowStart, 'start' => $windowStart],
            )
            ->expect('An UPDATE of rate_limits violates no constraint.');

        return $matched === 1;
    }
}
