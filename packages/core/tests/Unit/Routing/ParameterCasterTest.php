<?php

declare(strict_types=1);

namespace Plumber\Tests\Unit\Routing;

use DateTimeImmutable;
use Plumber\Http\Exception\HttpException;
use Plumber\Routing\Internal\ParameterCaster;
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

function plumberParamType(callable $function): ?ReflectionType
{
    return new ReflectionFunction($function(...))->getParameters()[0]->getType();
}

describe('ParameterCaster', function (): void {
    it('passes a value through when untyped, string or mixed', function (?ReflectionType $type): void {
        expect(ParameterCaster::cast('abc', $type))->toBe('abc');
    })->with([
        'untyped' => [fn() => plumberParamType(static fn($x) => 1)],
        'string' => [fn() => plumberParamType(static fn(string $x) => 1)],
        'mixed' => [fn() => plumberParamType(static fn(mixed $x) => 1)],
        'nullable string' => [fn() => plumberParamType(static fn(?string $x) => 1)],
    ]);

    it('casts to the declared type', function (callable $type, string $value, mixed $expected): void {
        expect(ParameterCaster::cast($value, $type()))->toBe($expected);
    })->with([
        'int' => [fn() => plumberParamType(static fn(int $x) => 1), '42', 42],
        'negative int' => [fn() => plumberParamType(static fn(int $x) => 1), '-7', -7],
        'zero' => [fn() => plumberParamType(static fn(int $x) => 1), '0', 0],
        'nullable int' => [fn() => plumberParamType(static fn(?int $x) => 1), '5', 5],
        'int max' => [fn() => plumberParamType(static fn(int $x) => 1), (string) PHP_INT_MAX, PHP_INT_MAX],
        'float' => [fn() => plumberParamType(static fn(float $x) => 1), '1.5', 1.5],
        'float from an int spelling' => [fn() => plumberParamType(static fn(float $x) => 1), '3', 3.0],
        'negative float' => [fn() => plumberParamType(static fn(float $x) => 1), '-0.25', -0.25],
        'float with a zero fraction' => [fn() => plumberParamType(static fn(float $x) => 1), '2.0', 2.0],
        'float with a multi-digit integer part' => [fn() => plumberParamType(static fn(float $x) => 1), '10.5', 10.5],
        'float with a zero inside the fraction' => [fn() => plumberParamType(static fn(float $x) => 1), '1.05', 1.05],
        'float from a multi-digit int spelling' => [fn() => plumberParamType(static fn(float $x) => 1), '100', 100.0],
        'bool true' => [fn() => plumberParamType(static fn(bool $x) => 1), 'true', true],
        'bool 1' => [fn() => plumberParamType(static fn(bool $x) => 1), '1', true],
        'bool false' => [fn() => plumberParamType(static fn(bool $x) => 1), 'false', false],
        'bool 0' => [fn() => plumberParamType(static fn(bool $x) => 1), '0', false],
        'int enum' => [fn() => plumberParamType(static fn(Level $x) => 1), '2', Level::High],
        'string enum' => [fn() => plumberParamType(static fn(Color $x) => 1), 'red', Color::Red],
        'nullable enum' => [fn() => plumberParamType(static fn(?Color $x) => 1), 'green', Color::Green],
    ]);

    it('takes the narrowest union member the value fits', function (callable $type, string $value, mixed $expected): void {
        expect(ParameterCaster::cast($value, $type()))->toBe($expected);
    })->with([
        'int|string, int' => [fn() => plumberParamType(static fn(int|string $x) => 1), '42', 42],
        'int|string, string' => [fn() => plumberParamType(static fn(int|string $x) => 1), 'abc', 'abc'],
        'int|string, non-canonical int' => [fn() => plumberParamType(static fn(int|string $x) => 1), '042', '042'],
        'string|int (declared the other way)' => [fn() => plumberParamType(static fn(string|int $x) => 1), '42', 42],
        'int|float, int' => [fn() => plumberParamType(static fn(int|float $x) => 1), '42', 42],
        'int|float, float' => [fn() => plumberParamType(static fn(int|float $x) => 1), '4.5', 4.5],
        'float|int, int' => [fn() => plumberParamType(static fn(float|int $x) => 1), '7', 7],
        'int|bool, 1' => [fn() => plumberParamType(static fn(int|bool $x) => 1), '1', 1],
        'int|bool, true' => [fn() => plumberParamType(static fn(int|bool $x) => 1), 'true', true],
        'bool|string, true' => [fn() => plumberParamType(static fn(bool|string $x) => 1), 'true', true],
        'bool|string, other' => [fn() => plumberParamType(static fn(bool|string $x) => 1), 'x', 'x'],
        'enum|string, enum' => [fn() => plumberParamType(static fn(Color|string $x) => 1), 'red', Color::Red],
        'enum|string, other' => [fn() => plumberParamType(static fn(Color|string $x) => 1), 'blue', 'blue'],
        'enum|int, int' => [fn() => plumberParamType(static fn(Color|int $x) => 1), '3', 3],
        'enum|int, enum' => [fn() => plumberParamType(static fn(Color|int $x) => 1), 'green', Color::Green],
        'int|string|null' => [fn() => plumberParamType(static fn(int|string|null $x) => 1), '9', 9],
        'enum|bool, bool wins a shared value' => [fn() => plumberParamType(static fn(Level|bool $x) => 1), '1', true],
        'bool|enum, bool wins a shared value' => [fn() => plumberParamType(static fn(bool|Level $x) => 1), '1', true],
        'enum|bool, enum' => [fn() => plumberParamType(static fn(Level|bool $x) => 1), '2', Level::High],
        'enum|int, int wins a shared value' => [fn() => plumberParamType(static fn(Level|int $x) => 1), '1', 1],
        'enum|float, float wins a shared value' => [fn() => plumberParamType(static fn(Level|float $x) => 1), '1', 1.0],
        'float overflow falls back to string' => [
            fn() => plumberParamType(static fn(float|string $x) => 1),
            '1' . str_repeat('0', 400),
            '1' . str_repeat('0', 400),
        ],
        'int overflow falls back to string' => [
            fn() => plumberParamType(static fn(int|string $x) => 1),
            '99999999999999999999',
            '99999999999999999999',
        ],
        'int overflow falls back to float' => [
            fn() => plumberParamType(static fn(int|float $x) => 1),
            '99999999999999999999',
            99_999_999_999_999_999_999.0,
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
        'int: letters' => [fn() => plumberParamType(static fn(int $x) => 1), 'abc'],
        'int: leading zero' => [fn() => plumberParamType(static fn(int $x) => 1), '042'],
        'int: plus sign' => [fn() => plumberParamType(static fn(int $x) => 1), '+1'],
        'int: minus zero' => [fn() => plumberParamType(static fn(int $x) => 1), '-0'],
        'int: leading space' => [fn() => plumberParamType(static fn(int $x) => 1), ' 42'],
        'int: trailing newline' => [fn() => plumberParamType(static fn(int $x) => 1), "42\n"],
        'int: float spelling' => [fn() => plumberParamType(static fn(int $x) => 1), '4.0'],
        'int: empty' => [fn() => plumberParamType(static fn(int $x) => 1), ''],
        'int: overflow' => [fn() => plumberParamType(static fn(int $x) => 1), '9223372036854775808'],
        'int: negative overflow' => [fn() => plumberParamType(static fn(int $x) => 1), '-9223372036854775809'],
        'float: letters' => [fn() => plumberParamType(static fn(float $x) => 1), 'abc'],
        'float: exponent' => [fn() => plumberParamType(static fn(float $x) => 1), '1e3'],
        'float: leading dot' => [fn() => plumberParamType(static fn(float $x) => 1), '.5'],
        'float: trailing dot' => [fn() => plumberParamType(static fn(float $x) => 1), '1.'],
        'float: leading zero' => [fn() => plumberParamType(static fn(float $x) => 1), '01.5'],
        'float: INF text' => [fn() => plumberParamType(static fn(float $x) => 1), 'INF'],
        'float: overflow to INF' => [fn() => plumberParamType(static fn(float $x) => 1), '1' . str_repeat('0', 400)],
        'float: negative overflow' => [fn() => plumberParamType(static fn(float $x) => 1), '-1' . str_repeat('0', 400)],
        'bool: yes' => [fn() => plumberParamType(static fn(bool $x) => 1), 'yes'],
        'bool: TRUE' => [fn() => plumberParamType(static fn(bool $x) => 1), 'TRUE'],
        'bool: 2' => [fn() => plumberParamType(static fn(bool $x) => 1), '2'],
        'int enum: unknown case' => [fn() => plumberParamType(static fn(Level $x) => 1), '9'],
        'int enum: non-canonical' => [fn() => plumberParamType(static fn(Level $x) => 1), '01'],
        'int enum: letters' => [fn() => plumberParamType(static fn(Level $x) => 1), 'high'],
        'string enum: unknown case' => [fn() => plumberParamType(static fn(Color $x) => 1), 'blue'],
        'string enum: wrong case' => [fn() => plumberParamType(static fn(Color $x) => 1), 'Red'],
        'unit enum' => [fn() => plumberParamType(static fn(Plain $x) => 1), 'One'],
        'class' => [fn() => plumberParamType(static fn(DateTimeImmutable $x) => 1), 'now'],
        'array' => [fn() => plumberParamType(static fn(array $x) => 1), 'a'],
        'int|float: letters' => [fn() => plumberParamType(static fn(int|float $x) => 1), 'abc'],
        'int|bool: letters' => [fn() => plumberParamType(static fn(int|bool $x) => 1), 'abc'],
        'int|Level: neither' => [fn() => plumberParamType(static fn(int|Level $x) => 1), 'abc'],
    ]);
});
