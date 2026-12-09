<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

use PDOException;

/**
 * An integrity constraint failed (SQLSTATE class 23: unique, foreign key, not null, check).
 * Portable across MySQL, PostgreSQL and SQLite, unlike driver error codes: a failed CHECK on MySQL, which has no
 * SQLSTATE of its own for it, comes with the SQLSTATE 23000 of MariaDB.
 *
 * $message is the driver's, for logs: it quotes the offending value and the key ("Duplicate entry 'a@b.c' for key
 * 'users.email'"), so map the violation to an error of your own before it reaches a client.
 */
final readonly class ConstraintViolation
{
    // ER_CHECK_CONSTRAINT_VIOLATED, which MySQL 8.0.16+ reports with the generic SQLSTATE HY000.
    private const int MYSQL_CHECK_VIOLATED = 3819;

    public function __construct(
        public string $sqlState,
        public string $message,
    ) {}

    /**
     * The violation, or null when the exception is something else (and must keep propagating).
     */
    public static function from(PDOException $e): ?self
    {
        $sqlState = (string) $e->getCode(); // PDOException's code is the SQLSTATE
        if ($sqlState === 'HY000' && ($e->errorInfo[1] ?? null) === self::MYSQL_CHECK_VIOLATED) {
            $sqlState = '23000';
        }

        return str_starts_with($sqlState, '23') ? new self($sqlState, $e->getMessage()) : null;
    }
}
