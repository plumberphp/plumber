<?php

declare(strict_types=1);

namespace Plumber\Database\ValueObject;

use BackedEnum;
use JsonSerializable;
use LogicException;
use TypeError;

/**
 * One fetched row. The typed getters keep `mixed` out of the application: a column that is
 * missing or of another type is a schema mismatch, so it throws (a defect), it isn't an Err.
 * For a nullable column, ask isNull() first. A Row is not a response: map it to a type of your own.
 */
final readonly class Row implements JsonSerializable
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
            : throw $this->mismatch($column, 'a string');
    }

    public function int(string $column): int
    {
        return is_int($this->columns[$column] ?? null)
            ? $this->columns[$column]
            : throw $this->mismatch($column, 'an int');
    }

    /**
     * A float, or an int column read as a float. NUMERIC and DECIMAL columns arrive as strings, which keep their
     * precision: read them with string().
     */
    public function float(string $column): float
    {
        // @mago-expect analysis:mixed-assignment
        $value = $this->columns[$column] ?? null;

        return is_float($value) || is_int($value)
            ? (float) $value
            : throw $this->mismatch(
                $column,
                'a float',
                is_string($value) ? ' (NUMERIC/DECIMAL? read it with string())' : '',
            );
    }

    /**
     * A boolean (PostgreSQL), or 0/1 (MySQL TINYINT(1), SQLite).
     */
    public function bool(string $column): bool
    {
        return match ($this->columns[$column] ?? null) {
            true, 1 => true,
            false, 0 => false,
            default => throw $this->mismatch($column, 'a bool'),
        };
    }

    /**
     * The case of `$enum` whose value the column holds.
     *
     * @template T of BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    public function enum(string $column, string $enum): BackedEnum
    {
        // @mago-expect analysis:mixed-assignment
        $value = $this->columns[$column] ?? null;
        $case = null;
        if (is_int($value) || is_string($value)) {
            try {
                // @mago-expect analysis:possibly-static-access-on-interface
                $case = $enum::tryFrom($value);
            } catch (TypeError) { // @mago-expect analysis:avoid-catching-error
                // The other type than the enum's (strict_types: tryFrom() doesn't coerce): a mismatch like the rest.
                $case = null;
            }
        }

        return $case ?? throw $this->mismatch($column, "a value of {$enum}");
    }

    /**
     * Whether the column is NULL. A column the row doesn't have throws, like the getters.
     */
    public function isNull(string $column): bool
    {
        return array_key_exists($column, $this->columns)
            ? $this->columns[$column] === null
            : throw new LogicException("The row has no column {$column}.");
    }

    /**
     * Encoding a Row would send every column it holds, a password hash or a token too, under a `columns` key.
     *
     * @throws LogicException always
     */
    #[\Override]
    public function jsonSerialize(): never
    {
        throw new LogicException(
            'Map the Row to a type of your own before encoding it: as is, it would send every column it holds.',
        );
    }

    private function mismatch(string $column, string $type, string $hint = ''): LogicException
    {
        return array_key_exists($column, $this->columns)
            ? new LogicException(sprintf(
                'Column %s holds %s, not %s%s.',
                $column,
                get_debug_type($this->columns[$column]),
                $type,
                $hint,
            ))
            : new LogicException("The row has no column {$column}.");
    }
}
