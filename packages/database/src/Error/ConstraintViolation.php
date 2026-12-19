<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

use JsonSerializable;
use PDOException;
use Plumber\Database\Internal\SqlState;

/**
 * An integrity constraint failed (SQLSTATE class 23: unique, foreign key, not null, check).
 * Portable across MySQL, PostgreSQL and SQLite, unlike driver error codes: a failed CHECK on MySQL, which has no
 * SQLSTATE of its own for it, comes with the SQLSTATE 23000 of MariaDB.
 *
 * $message is the driver's, for logs: it quotes the offending value and the key ("Duplicate entry 'a@b.c' for key
 * 'users.email'"), so map the violation to an error of your own before it reaches a client. json_encode() leaves it
 * out, for an Err that is encoded as it is.
 *
 * $driverCode is the driver's own code (PDOException::$errorInfo[1]). MySQL and MariaDB report every violation as
 * SQLSTATE 23000, and only this tells them apart: 1062 a duplicate key, 1452 a missing parent row, 1451 a row
 * still referenced, 1048 a NULL in a NOT NULL column, 3819 (MariaDB: 4025) a failed CHECK. PostgreSQL's SQLSTATE
 * already does (23505, 23503, 23502, 23514); SQLite has neither (19 for every violation).
 */
final readonly class ConstraintViolation implements JsonSerializable
{
    // ER_CHECK_CONSTRAINT_VIOLATED, which MySQL 8.0.16+ reports with the generic SQLSTATE HY000.
    private const int MYSQL_CHECK_VIOLATED = 3_819;

    public function __construct(
        public string $sqlState,
        public string $message,
        public ?int $driverCode = null,
    ) {}

    /**
     * The violation, or null when the exception is something else (and must keep propagating).
     */
    public static function from(PDOException $e): ?self
    {
        $sqlState = (string) $e->getCode(); // PDOException's code is the SQLSTATE
        $driverCode = is_int($e->errorInfo[1] ?? null) ? $e->errorInfo[1] : null;
        if ($sqlState === SqlState::GENERAL_ERROR && $driverCode === self::MYSQL_CHECK_VIOLATED) {
            $sqlState = SqlState::INTEGRITY_CONSTRAINT_VIOLATION;
        }

        return str_starts_with($sqlState, SqlState::INTEGRITY_CONSTRAINT_CLASS)
            ? new self($sqlState, $e->getMessage(), $driverCode)
            : null;
    }

    /**
     * Without $message, which quotes the offending value.
     *
     * @return array{sqlState: string, driverCode: ?int}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['sqlState' => $this->sqlState, 'driverCode' => $this->driverCode];
    }
}
