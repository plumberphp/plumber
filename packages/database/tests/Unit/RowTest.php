<?php

declare(strict_types=1);

use Plumber\Database\ValueObject\Row;

enum DatabaseRowStatus: string
{
    case Active = 'active';
}

enum DatabaseRowLevel: int
{
    case High = 3;
}

describe('Row', function (): void {
    it('returns typed columns', function (): void {
        $row = new Row(['name' => 'Ann', 'age' => 33, 'score' => 1.5, 'whole' => 2, 'on' => true, 'off' => 0]);

        expect($row->string('name'))->toBe('Ann')
            ->and($row->int('age'))->toBe(33)
            ->and($row->float('score'))->toBe(1.5)
            ->and($row->float('whole'))->toBe(2.0)
            ->and($row->bool('on'))->toBeTrue()
            ->and($row->bool('off'))->toBeFalse()
            ->and($row->columns)->toHaveCount(6);
    });

    it('reads 0/1 and booleans as bool', function (mixed $stored, bool $expected): void {
        expect(new Row(['flag' => $stored])->bool('flag'))->toBe($expected);
    })->with([
        'true' => [true, true],
        'false' => [false, false],
        '1' => [1, true],
        '0' => [0, false],
    ]);

    it('reads backed enums by value', function (): void {
        $row = new Row(['status' => 'active', 'level' => 3]);

        expect($row->enum('status', DatabaseRowStatus::class))->toBe(DatabaseRowStatus::Active)
            ->and($row->enum('level', DatabaseRowLevel::class))->toBe(DatabaseRowLevel::High);
    });

    it('tells NULL apart from a value', function (): void {
        $row = new Row(['nick' => null, 'name' => 'Ann']);

        expect($row->isNull('nick'))->toBeTrue()
            ->and($row->isNull('name'))->toBeFalse()
            ->and(fn() => $row->isNull('ghost'))->toThrow(LogicException::class, 'The row has no column ghost.');
    });

    it('throws on a missing or mistyped column', function (Closure $read, string $message): void {
        expect($read)->toThrow(LogicException::class, $message);
    })->with([
        'string of int' => [fn() => databaseRow()->string('age'), 'Column age holds int, not a string.'],
        'string null' => [fn() => databaseRow()->string('nothing'), 'Column nothing holds null, not a string.'],
        'string missing' => [fn() => databaseRow()->string('ghost'), 'The row has no column ghost.'],
        'int of string' => [fn() => databaseRow()->int('name'), 'Column name holds string, not an int.'],
        'float of decimal' => [
            fn() => databaseRow()->float('price'),
            'Column price holds string, not a float (NUMERIC/DECIMAL? read it with string()).',
        ],
        'float of null' => [fn() => databaseRow()->float('nothing'), 'Column nothing holds null, not a float.'],
        'bool of 2' => [fn() => databaseRow()->bool('two'), 'Column two holds int, not a bool.'],
        'bool of string' => [fn() => databaseRow()->bool('name'), 'Column name holds string, not a bool.'],
        'enum of unknown value' => [
            fn() => databaseRow()->enum('name', DatabaseRowStatus::class),
            'Column name holds string, not a value of DatabaseRowStatus.',
        ],
        'enum of null' => [
            fn() => databaseRow()->enum('nothing', DatabaseRowStatus::class),
            'Column nothing holds null, not a value of DatabaseRowStatus.',
        ],
        'enum of unknown int' => [
            fn() => databaseRow()->enum('age', DatabaseRowLevel::class),
            'Column age holds int, not a value of DatabaseRowLevel.',
        ],
        // the backing type decides, not the value: tryFrom() under strict_types would throw a TypeError
        'enum of int on a string enum' => [
            fn() => databaseRow()->enum('age', DatabaseRowStatus::class),
            'Column age holds int, not a value of DatabaseRowStatus.',
        ],
        'enum of string on an int enum' => [
            fn() => databaseRow()->enum('name', DatabaseRowLevel::class),
            'Column name holds string, not a value of DatabaseRowLevel.',
        ],
        'enum of digits on an int enum' => [
            fn() => databaseRow()->enum('digits', DatabaseRowLevel::class),
            'Column digits holds string, not a value of DatabaseRowLevel.',
        ],
    ]);

    // A response would otherwise carry {"columns": {...}}: every column, a password hash too.
    it('refuses to be encoded as JSON, nested in a response body too', function (): void {
        expect(fn() => json_encode(['user' => databaseRow()], JSON_THROW_ON_ERROR))
            ->toThrow(LogicException::class, 'Map the Row to a type of your own before encoding it');
    });
});

function databaseRow(): Row
{
    return new Row(['name' => 'Ann', 'age' => 33, 'nothing' => null, 'price' => '9.99', 'two' => 2, 'digits' => '3']);
}
