<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use BackedEnum;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use Plumber\Database\Contract\DatabaseInterface;

/**
 * Binds a statement's parameters with their PDO types, so an int is sent as an integer, a bool as a boolean and
 * null as NULL, where PDOStatement::execute($params) would send every value as a string (`false` as `''`).
 *
 * Parameters are a list for `?` placeholders or keyed by name for `:name` ones (the colon is optional). Anything
 * that could bind the wrong value is refused before the statement is executed: mixed keys, a name that can't be a
 * placeholder, the same name twice, a value of another type.
 *
 * @internal used by Database
 *
 * @see DatabaseInterface for the accepted forms
 */
final class Parameters
{
    private const string NAME = '/^:?[A-Za-z_][A-Za-z0-9_]*$/D'; // D: $ would also match before a final newline

    private function __construct() {}

    /**
     * Binds `$params` to `$statement` and executes it.
     *
     * @param array<array-key, mixed> $params
     *
     * @throws InvalidArgumentException when the parameters can't be bound as given, or don't match the statement's
     * placeholders
     * @throws PDOException when the execution fails for another reason
     */
    public static function execute(PDOStatement $statement, string $sql, array $params): void
    {
        $normalized = self::normalize($params);

        try {
            // @mago-expect analysis:mixed-assignment
            foreach ($normalized as $key => $value) {
                [$value, $type] = self::typed($key, $value);
                $statement->bindValue($key, $value, $type); // local: a failure here is always about the parameter
            }

            $statement->execute();
        } catch (PDOException $e) {
            throw self::isMismatch($e) ? self::mismatch($sql, $normalized, $e) : $e;
        }
    }

    /**
     * HY093 (invalid parameter number) from PDO and MySQL; SQLITE_RANGE (25) from SQLite, which only notices a value
     * without a placeholder. PostgreSQL reports a placeholder left without a value as 08P01, a protocol violation of
     * any kind: only its message (in the server's language) tells this one apart.
     */
    private static function isMismatch(PDOException $e): bool
    {
        return (
            $e->getCode() === 'HY093'
            || ($e->errorInfo[0] ?? null) === 'HY000'
            && ($e->errorInfo[1] ?? null) === 25
            || ($e->errorInfo[0] ?? null) === '08P01'
            && str_contains($e->getMessage(), 'bind message supplies')
        );
    }

    /** @param array<int|non-empty-string, mixed> $normalized */
    private static function mismatch(string $sql, array $normalized, PDOException $e): InvalidArgumentException
    {
        $given = $normalized === [] ? 'none' : implode(', ', array_map(self::describe(...), array_keys($normalized)));

        return new InvalidArgumentException(
            "The parameters don't match the placeholders (given: {$given}) of: {$sql}",
            previous: $e,
        );
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<int|non-empty-string, mixed> 1-based positions, or names with their colon
     */
    private static function normalize(array $params): array
    {
        if (array_is_list($params)) {
            return $params === [] ? [] : array_combine(range(1, count($params)), $params);
        }

        // Only integer keys, yet not 0, 1, 2…: what array_filter() or unset() leave behind, not a mix of the two forms.
        if (array_filter(array_keys($params), is_string(...)) === []) {
            throw new InvalidArgumentException(
                'Parameters given as a list must be keyed from 0 in order (wrap a filtered or sorted array in array_values()).',
            );
        }

        $named = [];
        // @mago-expect analysis:mixed-assignment
        foreach ($params as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException(
                    "Parameters are either a list, for ? placeholders, or keyed by name, for :name placeholders; key {$key} mixes the two.",
                );
            }

            if (preg_match(self::NAME, $key) !== 1) {
                throw new InvalidArgumentException(
                    "Parameter name '{$key}' can't be a placeholder: use letters, digits and underscores, not starting with a digit.",
                );
            }

            $name = ':' . ltrim($key, characters: ':');
            if (array_key_exists($name, $named)) {
                throw new InvalidArgumentException("Parameter {$name} is given twice (with and without its colon).");
            }

            $named[$name] = $value;
        }

        return $named;
    }

    /**
     * @return array{int|float|string|bool|null, int}
     */
    private static function typed(int|string $key, mixed $value): array
    {
        return match (true) {
            $value === null => [null, PDO::PARAM_NULL],
            is_bool($value) => [$value, PDO::PARAM_BOOL],
            is_int($value) => [$value, PDO::PARAM_INT],
            // PDO has no float type. (string) would round to `precision` (14 digits); var_export() gives the shortest
            // form that reads back as the same float, and is the same in every locale.
            is_float($value) => is_finite($value)
                ? [var_export($value, return: true), PDO::PARAM_STR]
                : throw new InvalidArgumentException(sprintf(
                    'Parameter %s is %s, which SQL has no portable form for.',
                    self::describe($key),
                    var_export($value, return: true),
                )),
            is_string($value) => [$value, PDO::PARAM_STR],
            $value instanceof BackedEnum => self::typed($key, $value->value),
            default => throw new InvalidArgumentException(sprintf(
                'Parameter %s is %s; bind an int, float, string, bool, backed enum or null.',
                self::describe($key),
                get_debug_type($value),
            )),
        };
    }

    private static function describe(int|string $key): string
    {
        return is_int($key) ? "#{$key}" : $key;
    }
}
