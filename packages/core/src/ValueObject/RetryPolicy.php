<?php

declare(strict_types=1);

namespace Plumber\ValueObject;

use InvalidArgumentException;

use function max;
use function min;
use function sprintf;

/**
 * How a queue retries a job that throws: at most $maxAttempts runs in all, waiting $backoffMs before the second run,
 * twice as long before the third, and so on, never longer than $maxBackoffMs. The defaults: 3 runs, 1 s then 2 s
 * apart. plumberphp/redis and plumberphp/rabbitmq take one: `new Redis($dsn, new RetryPolicy(maxAttempts: 5))`.
 */
final readonly class RetryPolicy
{
    /** The delay stops doubling here: 2^20 times the default 1 s is 12 days, well past any sensible $maxBackoffMs. */
    private const int MAX_DOUBLINGS = 20;

    /**
     * @throws InvalidArgumentException when $maxAttempts is below 1, $backoffMs is negative, or $maxBackoffMs is below
     *   $backoffMs
     */
    public function __construct(
        public int $maxAttempts = 3,
        public int $backoffMs = 1_000,
        public int $maxBackoffMs = 3_600_000,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException(sprintf('maxAttempts must be at least 1, got %d.', $maxAttempts));
        }

        if ($backoffMs < 0) {
            throw new InvalidArgumentException(sprintf('backoffMs must not be negative, got %d.', $backoffMs));
        }

        if ($maxBackoffMs < $backoffMs) {
            throw new InvalidArgumentException(sprintf(
                'maxBackoffMs must be at least backoffMs (%d), got %d.',
                $backoffMs,
                $maxBackoffMs,
            ));
        }
    }

    /**
     * Milliseconds to wait before the next run of a job whose run number $attempts failed: $backoffMs after the
     * first, then twice as long each time, up to $maxBackoffMs.
     */
    public function delayMs(int $attempts): int
    {
        // Past PHP_INT_MAX the product is a float, which min() then passes over for $maxBackoffMs.
        return min($this->backoffMs * (1 << min(max($attempts - 1, 0), self::MAX_DOUBLINGS)), $this->maxBackoffMs);
    }
}
