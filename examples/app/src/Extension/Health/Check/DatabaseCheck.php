<?php

declare(strict_types=1);

namespace App\Extension\Health\Check;

use App\{Extension\Health\Contract\HealthCheckInterface as HealthCheck, Extension\Health\Error\CheckFailed};
use PDOException;
use Plumber\{Database\Contract\DatabaseInterface as Database, Result\Result};

use function Plumber\Result\err;

/**
 * The database answers a query. Connecting is lazy, so this is also the first connection of a fresh worker.
 */
final readonly class DatabaseCheck implements HealthCheck
{
    public function __construct(
        private Database $db,
    ) {}

    // #region check
    #[\Override]
    #[\NoDiscard]
    public function check(): Result
    {
        try {
            return $this->db
                ->fetchOne('SELECT 1 AS ok')
                ->map(static fn(): null => null)
                ->mapErr(static fn(): CheckFailed => new CheckFailed('SELECT 1 returned no row.'));
        } catch (PDOException) {
            // The driver's message names the host and the user: it stays out of the answer.
            return err(new CheckFailed('The database is unreachable.'));
        }
    }

    // #endregion check
}
