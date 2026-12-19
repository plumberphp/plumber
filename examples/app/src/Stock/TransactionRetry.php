<?php

declare(strict_types=1);

namespace App\Stock;

use PDOException;
use Plumber\{Database\Contract\DatabaseInterface as Database, Result\Result};

/**
 * Runs a transaction again after a deadlock, a serialization failure or a busy SQLite file: the server rolled the
 * whole transaction back, so nothing of it is left to repeat. The work must only touch the database.
 */
final readonly class TransactionRetry
{
    /**
     * @template T
     * @template E
     *
     * @param callable(Database): Result<T, E> $work
     * @param positive-int $attempts
     *
     * @return Result<T, E>
     *
     * @throws PDOException any other failure at once, and the retryable one after the last attempt
     */
    public static function run(Database $db, callable $work, int $attempts = 3): Result
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $db->transaction($work);
            } catch (PDOException $e) {
                $busy = $e->getCode() === 'HY000' && in_array($e->errorInfo[1] ?? null, [5, 6], strict: true);
                if (!$busy && !in_array($e->getCode(), ['40001', '40P01'], strict: true) || $attempt >= $attempts) {
                    throw $e;
                }

                usleep(random_int(10_000, max: 50_000) * $attempt); // back off, so both don't collide again
            }
        }
    }
}
