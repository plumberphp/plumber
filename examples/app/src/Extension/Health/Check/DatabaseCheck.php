<?php

declare(strict_types=1);

namespace App\Extension\Health\Check;

use App\Extension\Health\Contract\HealthCheckInterface;
use App\Extension\Health\Error\CheckFailed;
use PDOException;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Result\Result;

use function Plumber\Result\err;

/**
 * The database answers a query. Connecting is lazy, so this is also the first connection of a fresh worker.
 */
final readonly class DatabaseCheck implements HealthCheckInterface
{
    public function __construct(
        private DatabaseInterface $db,
    ) {}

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
            // The message names the host and the user: logged by the driver, not sent to whoever asked.
            return err(new CheckFailed('The database is unreachable.'));
        }
    }
}
