<?php

declare(strict_types=1);

use NandorDudas\Plumber\Database\ValueObject\Row;

enum PlumberRowStatus: string
{
    case Active = 'active';
}

enum PlumberRowLevel: int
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

        expect($row->enum('status', PlumberRowStatus::class))->toBe(PlumberRowStatus::Active)
            ->and($row->enum('level', PlumberRowLevel::class))->toBe(PlumberRowLevel::High);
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
        'string of int' => [fn() => plumberRow()->string('age'), 'Column age holds int, not a string.'],
        'string null' => [fn() => plumberRow()->string('nothing'), 'Column nothing holds null, not a string.'],
        'string missing' => [fn() => plumberRow()->string('ghost'), 'The row has no column ghost.'],
        'int of string' => [fn() => plumberRow()->int('name'), 'Column name holds string, not an int.'],
        'float of decimal' => [
            fn() => plumberRow()->float('price'),
            'Column price holds string, not a float (NUMERIC/DECIMAL? read it with string()).',
        ],
        'float of null' => [fn() => plumberRow()->float('nothing'), 'Column nothing holds null, not a float.'],
        'bool of 2' => [fn() => plumberRow()->bool('two'), 'Column two holds int, not a bool.'],
        'bool of string' => [fn() => plumberRow()->bool('name'), 'Column name holds string, not a bool.'],
        'enum of unknown value' => [
            fn() => plumberRow()->enum('name', PlumberRowStatus::class),
            'Column name holds string, not a value of PlumberRowStatus.',
        ],
        'enum of null' => [
            fn() => plumberRow()->enum('nothing', PlumberRowStatus::class),
            'Column nothing holds null, not a value of PlumberRowStatus.',
        ],
    ]);
});

function plumberRow(): Row
{
    return new Row(['name' => 'Ann', 'age' => 33, 'nothing' => null, 'price' => '9.99', 'two' => 2]);
}
