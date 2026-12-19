<?php

declare(strict_types=1);

use App\Realtime\Cbor;

describe('Cbor', function (): void {
    it('encodes the RFC 8949 appendix A examples', function (mixed $value, string $hex): void {
        expect(bin2hex(Cbor::encode($value)))->toBe($hex);
    })->with([
        [0, '00'],
        [23, '17'],
        [24, '1818'],
        [1_000, '1903e8'],
        [1_000_000, '1a000f4240'],
        [4_294_967_296, '1b0000000100000000'],
        [-1, '20'],
        [-1_000, '3903e7'],
        [1.1, 'fb3ff199999999999a'],
        [false, 'f4'],
        [true, 'f5'],
        [null, 'f6'],
        ['', '60'],
        ['IETF', '6449455446'],
        ["\xff\xfe", '42fffe'],
        [[], '80'],
        [[1, 2, 3], '83010203'],
        [['a' => 1, 'b' => [2, 3]], 'a26161016162820203'],
    ]);

    it('round-trips what it encodes, and validates it without decoding it', function (mixed $value): void {
        expect(Cbor::decode(Cbor::encode($value)))->toBe($value)
            ->and(fn() => Cbor::validate(Cbor::encode($value)))->not->toThrow(InvalidArgumentException::class);
    })->with([
        'int' => [PHP_INT_MAX],
        'min int' => [PHP_INT_MIN],
        'float' => [-4.1],
        'text' => ['héllo'],
        'bytes' => ["\x00\xff"],
        'nested' => [['id' => 7, 'tags' => ['a', 'b'], 'meta' => ['ok' => true, 'x' => null]]],
        'long text' => [str_repeat('x', 70_000)],
    ]);

    it('decodes single-precision floats', function (): void {
        expect(Cbor::decode(hex2bin('fa47c35000')))->toBe(100_000.0);
    });

    it('refuses what it cannot or must not decode, and validate() does too', function (string $hex): void {
        expect(fn() => Cbor::decode((string) hex2bin($hex)))->toThrow(InvalidArgumentException::class)
            ->and(fn() => Cbor::validate((string) hex2bin($hex)))->toThrow(InvalidArgumentException::class);
    })->with([
        'truncated' => ['1903'],
        'trailing bytes' => ['0000'],
        'list longer than the data' => ['9affffffff'],
        'indefinite length' => ['9fff'],
        'tag' => ['c074323031332d30332d32315432303a30343a30305a'],
        'half float' => ['f93c00'],
        'integer beyond PHP_INT_MAX' => ['1bffffffffffffffff'],
        'text that is not UTF-8' => ['61ff'],
        'map key that is a list' => ['a1800000'],
        'nesting too deep' => [str_repeat('81', 40) . '00'],
    ]);

    it('refuses a value it has no type for', function (): void {
        expect(fn() => Cbor::encode(new stdClass()))->toThrow(InvalidArgumentException::class);
    });
});
