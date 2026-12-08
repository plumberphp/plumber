<?php

declare(strict_types=1);

use NandorDudas\Plumber\Database\ValueObject\Row;

describe('Row', function (): void {
    it('returns typed columns', function (): void {
        $row = new Row(['name' => 'Ann', 'age' => 33]);

        expect($row->string('name'))->toBe('Ann')
            ->and($row->int('age'))->toBe(33)
            ->and($row->columns)->toBe(['name' => 'Ann', 'age' => 33]);
    });

    it('throws on a missing or mistyped column', function (string $method, string $column, string $message): void {
        $row = new Row(['name' => 'Ann', 'age' => 33, 'nothing' => null]);

        expect(fn() => $row->{$method}($column))->toThrow(LogicException::class, $message);
    })->with([
        'string of int' => ['string', 'age', 'Column age is not a string.'],
        'string missing' => ['string', 'ghost', 'Column ghost is not a string.'],
        'string null' => ['string', 'nothing', 'Column nothing is not a string.'],
        'int of string' => ['int', 'name', 'Column name is not a int.'],
        'int missing' => ['int', 'ghost', 'Column ghost is not a int.'],
    ]);
});
