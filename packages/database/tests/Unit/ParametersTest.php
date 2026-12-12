<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Tests\Support\ScriptedPdo;

enum DatabaseParamStatus: string
{
    case Active = 'active';
}

enum DatabaseParamLevel: int
{
    case High = 3;
}

enum DatabaseUnitEnum
{
    case One;
}

function databaseParamsDb(): Database
{
    return new Database(new Sqlite());
}

describe('binding', function (): void {
    it('binds each value with its type', function (): void {
        $row = databaseParamsDb()
            ->fetchOne('SELECT typeof(?) AS i, typeof(?) AS f, typeof(?) AS s, typeof(?) AS b, typeof(?) AS n', [
                42,
                1.5,
                'x',
                false,
                null,
            ])
            ->unwrap();

        expect($row->columns)->toBe(['i' => 'integer', 'f' => 'text', 's' => 'text', 'b' => 'integer', 'n' => 'null']);
    });

    it('binds booleans as 1 and 0, not as text', function (): void {
        $row = databaseParamsDb()->fetchOne('SELECT ? AS yes, ? AS no', [true, false])->unwrap();

        expect($row->bool('yes'))->toBeTrue()
            ->and($row->bool('no'))->toBeFalse();
    });

    it('binds a float in its shortest round-trip form, without rounding', function (float $value, string $sent): void {
        $row = databaseParamsDb()->fetchOne('SELECT ? AS sent, CAST(? AS REAL) = ? AS same', [$value, $value, $value])->unwrap();

        expect($row->string('sent'))->toBe($sent)
            ->and($row->bool('same'))->toBeTrue();
    })->with([
        'no exact binary form' => [0.1 + 0.2, '0.30000000000000004'],
        'short' => [0.1, '0.1'],
        'whole' => [2.0, '2.0'],
        'huge' => [1.0e25, '1.0E+25'],
        'negative tiny' => [-1.5e-10, '-1.5E-10'],
    ]);

    it('binds a backed enum as its value', function (): void {
        $row = databaseParamsDb()
            ->fetchOne('SELECT :status AS status, typeof(:level) AS level', [
                'status' => DatabaseParamStatus::Active,
                'level' => DatabaseParamLevel::High,
            ])
            ->unwrap();

        expect($row->columns)->toBe(['status' => 'active', 'level' => 'integer']);
    });

    it('binds by position or by name, with or without the colon', function (array $params): void {
        expect(databaseParamsDb()->fetchOne('SELECT :a AS a, :b AS b', $params)->unwrap()->columns)
            ->toBe(['a' => 1, 'b' => 'two']);
    })->with([
        'names' => [['a' => 1, 'b' => 'two']],
        'colons' => [[':a' => 1, ':b' => 'two']],
        'both styles of name' => [['a' => 1, ':b' => 'two']],
        'named in any order' => [['b' => 'two', 'a' => 1]],
    ]);

    it('binds positional parameters in order', function (): void {
        expect(databaseParamsDb()->fetchOne('SELECT ? AS a, ? AS b', [1, 'two'])->unwrap()->columns)
            ->toBe(['a' => 1, 'b' => 'two']);
    });

    it('runs a statement without parameters', function (): void {
        expect(databaseParamsDb()->fetchOne('SELECT 1 AS one')->unwrap()->int('one'))->toBe(1);
    });

    it('binds through execute(), query() and fetchAll() too', function (): void {
        $db = databaseParamsDb();
        $db->execute('CREATE TABLE flags (name TEXT NOT NULL, on_ INTEGER NOT NULL)')->unwrap();

        expect($db->execute('INSERT INTO flags (name, on_) VALUES (:name, :on)', ['name' => 'beta', 'on' => true])->unwrap())
            ->toBe(1)
            ->and($db->fetchAll('SELECT on_ FROM flags WHERE on_ = ?', [true])[0]->bool('on_'))->toBeTrue()
            ->and($db->query('SELECT name FROM flags WHERE on_ = :on', ['on' => true])->all()[0]->string('name'))
            ->toBe('beta');
    });
});

describe('refused parameters', function (): void {
    // The statement is prepared by then, but a binding that could be wrong must never run it.
    it('refuses what could bind the wrong value, without executing the statement', function (
        string $sql,
        array $params,
        string $message,
    ): void {
        $db = databaseParamsDb();
        $pdo = new ScriptedPdo();
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

        expect(fn() => $db->fetchAll($sql, $params))->toThrow(InvalidArgumentException::class, $message);

        expect($pdo->executes)->toBe(0);
    })->with([
        'mixed list and names' => [
            'SELECT :a, ?',
            ['a' => 1, 2],
            'Parameters are either a list, for ? placeholders, or keyed by name, for :name placeholders; key 0 mixes the two.',
        ],
        // Nothing is mixed in these: they are what array_filter() and unset() leave behind.
        'a list with a gap' => [
            'SELECT ?, ?',
            [0 => 1, 2 => 2],
            'Parameters given as a list must be keyed from 0 in order (wrap a filtered or sorted array in array_values()).',
        ],
        'a list that starts at 1' => [
            'SELECT ?, ?',
            [1 => 1, 2 => 2],
            'Parameters given as a list must be keyed from 0 in order (wrap a filtered or sorted array in array_values()).',
        ],
        'a gapped list with a name after it' => [
            'SELECT ?, :a',
            [0 => 1, 'a' => 2],
            'Parameters are either a list, for ? placeholders, or keyed by name, for :name placeholders; key 0 mixes the two.',
        ],
        'a name with a dash' => [
            'SELECT 1',
            ['user-id' => 1],
            "Parameter name 'user-id' can't be a placeholder: use letters, digits and underscores, not starting with a digit.",
        ],
        'a name with a trailing newline' => [
            'SELECT :id',
            ["id\n" => 1],
            "Parameter name 'id\n' can't be a placeholder",
        ],
        'a name with a colon and a trailing newline' => [
            'SELECT :id',
            [":id\n" => 1],
            "Parameter name ':id\n' can't be a placeholder",
        ],
        'an empty name' => [
            'SELECT 1',
            ['' => 1],
            "Parameter name '' can't be a placeholder",
        ],
        'a name given twice' => [
            'SELECT :id',
            ['id' => 1, ':id' => 2],
            'Parameter :id is given twice (with and without its colon).',
        ],
        'an array value' => [
            'SELECT ?',
            [[1, 2]],
            'Parameter #1 is array; bind an int, float, string, bool, backed enum or null.',
        ],
        'an object value' => [
            'SELECT :at',
            ['at' => new DateTimeImmutable('2026-01-01')],
            'Parameter :at is DateTimeImmutable; bind an int, float, string, bool, backed enum or null.',
        ],
        'NAN' => [
            'SELECT ?',
            [NAN],
            'Parameter #1 is NAN, which SQL has no portable form for.',
        ],
        'INF' => [
            'SELECT :x',
            ['x' => -INF],
            'Parameter :x is -INF, which SQL has no portable form for.',
        ],
        'a unit enum' => [
            'SELECT ?',
            [DatabaseUnitEnum::One],
            'Parameter #1 is DatabaseUnitEnum; bind',
        ],
    ]);

    // Only the driver can tell: SQLite and the servers report it when the statement runs, or when a value is bound.
    it('refuses a value the statement has no placeholder for', function (
        string $sql,
        array $params,
        string $message,
    ): void {
        expect(fn() => databaseParamsDb()->fetchAll($sql, $params))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'a name the statement lacks' => [
            'SELECT :id',
            ['id' => 1, 'extra' => 2],
            "The parameters don't match the placeholders (given: :id, :extra) of: SELECT :id",
        ],
        'a position the statement lacks' => [
            'SELECT ?',
            [1, 2],
            "The parameters don't match the placeholders (given: #1, #2) of: SELECT ?",
        ],
        'names for ? placeholders' => [
            'SELECT ?',
            ['id' => 1],
            "The parameters don't match the placeholders (given: :id) of: SELECT ?",
        ],
    ]);

    it('explains a mismatch MySQL or PostgreSQL report (HY093), at bind or execute', function (
        string $stage,
        array $params,
        string $given,
    ): void {
        $db = databaseParamsDb();
        $pdo = new ScriptedPdo();
        $pdo->{$stage} = ScriptedPdo::invalidParameterNumber();
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT :a AS a, :b AS b', $params))->toThrow(
            InvalidArgumentException::class,
            "The parameters don't match the placeholders (given: {$given}) of: SELECT :a AS a, :b AS b",
        )
            ->and($db->isConnected)->toBeTrue();
    })->with([
        'missing value at execute' => ['executeFailure', ['a' => 1], ':a'],
        'no values at execute' => ['executeFailure', [], 'none'],
        'unknown name at bind' => ['bindFailure', ['a' => 1, 'c' => 3], ':a, :c'],
    ]);

    it('explains the mismatch PostgreSQL reports as a protocol violation (08P01), and keeps the connection', function (
        array $params,
        string $given,
    ): void {
        $db = new Database(new Postgres('app', 'app', '')); // 08P01 is PostgreSQL's own mismatch signal
        $pdo = new ScriptedPdo();
        $pdo->executeFailure = ScriptedPdo::protocolViolation();
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT :a AS a, :b AS b', $params))->toThrow(
            InvalidArgumentException::class,
            "The parameters don't match the placeholders (given: {$given}) of: SELECT :a AS a, :b AS b",
        )
            ->and($db->isConnected)->toBeTrue();
    })->with([
        'missing value' => [['a' => 1], ':a'],
        'no values' => [[], 'none'],
    ]);

    it('leaves any other protocol violation (08P01) alone', function (): void {
        $db = databaseParamsDb();
        $pdo = new ScriptedPdo();
        $pdo->executeFailure = ScriptedPdo::protocolViolation('invalid message format');
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT :a AS a', ['a' => 1]))->toThrow(PDOException::class, 'invalid message format');
    });

    // The servers refuse it (above): a test that passes on SQLite alone proves nothing about the missing value.
    it('binds a placeholder left without a value as NULL on SQLite', function (
        string $sql,
        array $params,
        array $expected,
    ): void {
        expect(databaseParamsDb()->fetchOne($sql, $params)->unwrap()->columns)->toBe($expected);
    })->with([
        'named' => ['SELECT :a AS a, :b AS b', ['a' => 1], ['a' => 1, 'b' => null]],
        'positional' => ['SELECT ? AS a, ? AS b', [1], ['a' => 1, 'b' => null]],
        'no values at all' => ['SELECT ? AS a', [], ['a' => null]],
    ]);

    it('passes other bind failures through unchanged', function (): void {
        $db = databaseParamsDb();
        $pdo = new ScriptedPdo();
        $pdo->bindFailure = ScriptedPdo::lost();
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT ?', [1]))->toThrow(PDOException::class, 'MySQL server has gone away');
    });

    it('keeps the driver\'s exception as the cause', function (): void {
        try {
            (void) databaseParamsDb()->fetchAll('SELECT :id', ['id' => 1, 'extra' => 2]);
        } catch (InvalidArgumentException $e) {
            expect($e->getPrevious())->toBeInstanceOf(PDOException::class);

            return;
        }

        throw new LogicException('Expected an InvalidArgumentException.');
    });
});
