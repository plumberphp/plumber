<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\ValueObject;

use LogicException;

/**
 * One fetched row. The typed getters keep `mixed` out of the application: a column that is
 * missing or of another type is a schema mismatch, so it throws (a defect), it isn't an Err.
 */
final readonly class Row
{
    /**
     * @param array<string, mixed> $columns
     */
    public function __construct(
        public array $columns,
    ) {}

    public function string(string $column): string
    {
        return is_string($this->columns[$column] ?? null)
            ? $this->columns[$column]
            : throw $this->mismatch($column, 'string');
    }

    public function int(string $column): int
    {
        return is_int($this->columns[$column] ?? null)
            ? $this->columns[$column]
            : throw $this->mismatch($column, 'int');
    }

    private function mismatch(string $column, string $type): LogicException
    {
        return new LogicException("Column {$column} is not a {$type}.");
    }
}
