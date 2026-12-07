<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Unit\Routing;

use DateTimeImmutable;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Routing\Internal\ParameterCaster;
use ReflectionFunction;
use ReflectionType;

enum Level: int
{
    case Low = 1;
    case High = 2;
}

enum Color: string
{
    case Red = 'red';
    case Green = 'green';
}

enum Plain
{
    case One;
}

function paramType(callable $function): ?ReflectionType
{
    return new ReflectionFunction($function(...))->getParameters()[0]->getType();
}

describe('ParameterCaster', function (): void {
    it('passes a value through when untyped, string or mixed', function (?ReflectionType $type): void {
        expect(ParameterCaster::cast('abc', $type))->toBe('abc');
    })->with([
        'untyped' => [fn() => paramType(static fn($x) => 1)],
        'string' => [fn() => paramType(static fn(string $x) => 1)],
        'mixed' => [fn() => paramType(static fn(mixed $x) => 1)],
        'nullable string' => [fn() => paramType(static fn(?string $x) => 1)],
    ]);

    it('casts to the declared type', function (callable $type, string $value, mixed $expected): void {
        expect(ParameterCaster::cast($value, $type()))->toBe($expected);
    })->with([
        'int' => [fn() => paramType(static fn(int $x) => 1), '42', 42],
        'negative int' => [fn() => paramType(static fn(int $x) => 1), '-7', -7],
        'zero' => [fn() => paramType(static fn(int $x) => 1), '0', 0],
        'nullable int' => [fn() => paramType(static fn(?int $x) => 1), '5', 5],
        'int max' => [fn() => paramType(static fn(int $x) => 1), (string) PHP_INT_MAX, PHP_INT_MAX],
        'float' => [fn() => paramType(static fn(float $x) => 1), '1.5', 1.5],
        'float from an int spelling' => [fn() => paramType(static fn(float $x) => 1), '3', 3.0],
        'negative float' => [fn() => paramType(static fn(float $x) => 1), '-0.25', -0.25],
        'bool true' => [fn() => paramType(static fn(bool $x) => 1), 'true', true],
        'bool 1' => [fn() => paramType(static fn(bool $x) => 1), '1', true],
        'bool false' => [fn() => paramType(static fn(bool $x) => 1), 'false', false],
        'bool 0' => [fn() => paramType(static fn(bool $x) => 1), '0', false],
        'int enum' => [fn() => paramType(static fn(Level $x) => 1), '2', Level::High],
        'string enum' => [fn() => paramType(static fn(Color $x) => 1), 'red', Color::Red],
        'nullable enum' => [fn() => paramType(static fn(?Color $x) => 1), 'green', Color::Green],
    ]);

    it('takes the narrowest union member the value fits', function (callable $type, string $value, mixed $expected): void {
        expect(ParameterCaster::cast($value, $type()))->toBe($expected);
    })->with([
        'int|string, int' => [fn() => paramType(static fn(int|string $x) => 1), '42', 42],
        'int|string, string' => [fn() => paramType(static fn(int|string $x) => 1), 'abc', 'abc'],
        'int|string, non-canonical int' => [fn() => paramType(static fn(int|string $x) => 1), '042', '042'],
        'string|int (declared the other way)' => [fn() => paramType(static fn(string|int $x) => 1), '42', 42],
        'int|float, int' => [fn() => paramType(static fn(int|float $x) => 1), '42', 42],
        'int|float, float' => [fn() => paramType(static fn(int|float $x) => 1), '4.5', 4.5],
        'float|int, int' => [fn() => paramType(static fn(float|int $x) => 1), '7', 7],
        'int|bool, 1' => [fn() => paramType(static fn(int|bool $x) => 1), '1', 1],
        'int|bool, true' => [fn() => paramType(static fn(int|bool $x) => 1), 'true', true],
        'bool|string, true' => [fn() => paramType(static fn(bool|string $x) => 1), 'true', true],
        'bool|string, other' => [fn() => paramType(static fn(bool|string $x) => 1), 'x', 'x'],
        'enum|string, enum' => [fn() => paramType(static fn(Color|string $x) => 1), 'red', Color::Red],
        'enum|string, other' => [fn() => paramType(static fn(Color|string $x) => 1), 'blue', 'blue'],
        'enum|int, int' => [fn() => paramType(static fn(Color|int $x) => 1), '3', 3],
        'enum|int, enum' => [fn() => paramType(static fn(Color|int $x) => 1), 'green', Color::Green],
        'int|string|null' => [fn() => paramType(static fn(int|string|null $x) => 1), '9', 9],
        'float overflow falls back to string' => [
            fn() => paramType(static fn(float|string $x) => 1),
            '1' . str_repeat('0', 400),
            '1' . str_repeat('0', 400),
        ],
        'int overflow falls back to string' => [
            fn() => paramType(static fn(int|string $x) => 1),
            '99999999999999999999',
            '99999999999999999999',
        ],
        'int overflow falls back to float' => [
            fn() => paramType(static fn(int|float $x) => 1),
            '99999999999999999999',
            99999999999999999999.0,
        ],
    ]);

    it('is a 404 when the value does not fit', function (callable $type, string $value): void {
        $type = $type();
        $caught = null;

        try {
            ParameterCaster::cast($value, $type);
        } catch (HttpException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(HttpException::class)->and($caught?->status)->toBe(404);
    })->with([
        'int: letters' => [fn() => paramType(static fn(int $x) => 1), 'abc'],
        'int: leading zero' => [fn() => paramType(static fn(int $x) => 1), '042'],
        'int: plus sign' => [fn() => paramType(static fn(int $x) => 1), '+1'],
        'int: minus zero' => [fn() => paramType(static fn(int $x) => 1), '-0'],
        'int: leading space' => [fn() => paramType(static fn(int $x) => 1), ' 42'],
        'int: trailing newline' => [fn() => paramType(static fn(int $x) => 1), "42\n"],
        'int: float spelling' => [fn() => paramType(static fn(int $x) => 1), '4.0'],
        'int: empty' => [fn() => paramType(static fn(int $x) => 1), ''],
        'int: overflow' => [fn() => paramType(static fn(int $x) => 1), '9223372036854775808'],
        'int: negative overflow' => [fn() => paramType(static fn(int $x) => 1), '-9223372036854775809'],
        'float: letters' => [fn() => paramType(static fn(float $x) => 1), 'abc'],
        'float: exponent' => [fn() => paramType(static fn(float $x) => 1), '1e3'],
        'float: leading dot' => [fn() => paramType(static fn(float $x) => 1), '.5'],
        'float: trailing dot' => [fn() => paramType(static fn(float $x) => 1), '1.'],
        'float: leading zero' => [fn() => paramType(static fn(float $x) => 1), '01.5'],
        'float: INF text' => [fn() => paramType(static fn(float $x) => 1), 'INF'],
        'float: overflow to INF' => [fn() => paramType(static fn(float $x) => 1), '1' . str_repeat('0', 400)],
        'float: negative overflow' => [fn() => paramType(static fn(float $x) => 1), '-1' . str_repeat('0', 400)],
        'bool: yes' => [fn() => paramType(static fn(bool $x) => 1), 'yes'],
        'bool: TRUE' => [fn() => paramType(static fn(bool $x) => 1), 'TRUE'],
        'bool: 2' => [fn() => paramType(static fn(bool $x) => 1), '2'],
        'int enum: unknown case' => [fn() => paramType(static fn(Level $x) => 1), '9'],
        'int enum: non-canonical' => [fn() => paramType(static fn(Level $x) => 1), '01'],
        'int enum: letters' => [fn() => paramType(static fn(Level $x) => 1), 'high'],
        'string enum: unknown case' => [fn() => paramType(static fn(Color $x) => 1), 'blue'],
        'string enum: wrong case' => [fn() => paramType(static fn(Color $x) => 1), 'Red'],
        'unit enum' => [fn() => paramType(static fn(Plain $x) => 1), 'One'],
        'class' => [fn() => paramType(static fn(DateTimeImmutable $x) => 1), 'now'],
        'array' => [fn() => paramType(static fn(array $x) => 1), 'a'],
        'int|float: letters' => [fn() => paramType(static fn(int|float $x) => 1), 'abc'],
        'int|bool: letters' => [fn() => paramType(static fn(int|bool $x) => 1), 'abc'],
        'int|Level: neither' => [fn() => paramType(static fn(int|Level $x) => 1), 'abc'],
    ]);
});
