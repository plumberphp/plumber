<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

use PDOException;

/**
 * An integrity constraint failed (SQLSTATE class 23: unique, foreign key, not null, check).
 * Portable across MySQL, PostgreSQL and SQLite, unlike driver error codes.
 */
final readonly class ConstraintViolation
{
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

        return str_starts_with($sqlState, '23') ? new self($sqlState, $e->getMessage()) : null;
    }
}
