<?php

declare(strict_types=1);

namespace App\Realtime;

use InvalidArgumentException;

/**
 * A small CBOR (RFC 8949) codec for the types a message needs: integers, floats, text, bytes, booleans, null,
 * lists and maps. A string that is valid UTF-8 is text, any other is a byte string; an array that is a list
 * is an array, any other a map. No tags, no indefinite lengths (decode refuses them).
 */
// @mago-expect lint:kan-defect
final class Cbor
{
    /** The deepest an item may be nested: the outermost is at 0. */
    public const int MAX_DEPTH = 32;

    /**
     * @throws InvalidArgumentException for a value CBOR has no type for here (an object, a resource)
     */
    public static function encode(mixed $value): string
    {
        return match (true) {
            $value === null => "\xf6",
            $value === false => "\xf4",
            $value === true => "\xf5",
            is_int($value) => $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value),
            is_float($value) => "\xfb" . pack('E', $value),
            is_string($value) => mb_check_encoding($value, 'UTF-8')
                ? self::head(3, strlen($value)) . $value
                : self::head(2, strlen($value)) . $value,
            is_array($value) => self::encodeArray($value),
            default => throw new InvalidArgumentException('Cannot encode a ' . get_debug_type($value) . ' as CBOR.'),
        };
    }

    /**
     * @throws InvalidArgumentException for malformed, truncated, oversized or unsupported input
     */
    public static function decode(string $data): mixed
    {
        return self::item($data, build: true);
    }

    /**
     * Checks that $data is one item decode() takes, without building it: decoded, a list of a list takes a PHP array
     * of some 184 bytes for each byte on the wire.
     *
     * @param int $maxDepth the deepest an item may be nested (decode() takes MAX_DEPTH): less leaves room to nest
     *                      $data in another item that decode() still takes
     *
     * @throws InvalidArgumentException as decode() does
     */
    public static function validate(string $data, int $maxDepth = self::MAX_DEPTH): void
    {
        self::item($data, build: false, depth: self::MAX_DEPTH - $maxDepth);
    }

    private static function item(string $data, bool $build, int $depth = 0): mixed
    {
        $offset = 0;
        // @mago-expect analysis:mixed-assignment
        $value = self::read($data, $offset, $depth, $build);

        if ($offset !== strlen($data)) {
            throw new InvalidArgumentException('Trailing bytes after the CBOR item.');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function encodeArray(array $value): string
    {
        if (array_is_list($value)) {
            return self::head(4, count($value)) . implode('', array_map(self::encode(...), $value));
        }

        $out = self::head(5, count($value));

        // @mago-expect analysis:mixed-assignment
        foreach ($value as $key => $item) {
            $out .= self::encode($key) . self::encode($item);
        }

        return $out;
    }

    private static function head(int $major, int $length): string
    {
        $major <<= 5;

        return match (true) {
            $length < 24 => chr($major | $length),
            $length < 0x100 => chr($major | 24) . chr($length),
            $length < 0x10000 => chr($major | 25) . pack('n', $length),
            $length < 0x100000000 => chr($major | 26) . pack('N', $length),
            default => chr($major | 27) . pack('J', $length),
        };
    }

    /**
     * @param bool $build false walks the item without keeping its lists and maps: they come back empty
     */
    private static function read(string $data, int &$offset, int $depth, bool $build): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('CBOR nested too deeply.');
        }

        $initial = ord(self::take($data, $offset, 1));
        $major = $initial >> 5;
        $info = $initial & 31;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22 => null,
                26 => unpack('G', self::take($data, $offset, 4))[1],
                27 => unpack('E', self::take($data, $offset, 8))[1],
                default => throw new InvalidArgumentException("Unsupported CBOR simple value or float ({$info})."),
            };
        }

        $length = self::length($data, $offset, $info);

        return match ($major) {
            0 => $length,
            1 => -1 - $length,
            2 => self::take($data, $offset, $length),
            3 => self::text(self::take($data, $offset, $length)),
            4 => self::items($data, $offset, $length, $depth, $build),
            5 => self::map($data, $offset, $length, $depth, $build),
            default => throw new InvalidArgumentException("Unsupported CBOR major type {$major}."),
        };
    }

    private static function length(string $data, int &$offset, int $info): int
    {
        $length = match (true) {
            $info < 24 => $info,
            $info === 24 => ord(self::take($data, $offset, 1)),
            $info === 25 => unpack('n', self::take($data, $offset, 2))[1],
            $info === 26 => unpack('N', self::take($data, $offset, 4))[1],
            $info === 27 => unpack('J', self::take($data, $offset, 8))[1],
            default => throw new InvalidArgumentException('Indefinite-length or reserved CBOR item.'),
        };

        if ($length < 0) {
            throw new InvalidArgumentException('CBOR integer or length beyond the PHP integer range.');
        }

        return $length;
    }

    private static function take(string $data, int &$offset, int $length): string
    {
        if ($length > (strlen($data) - $offset)) {
            throw new InvalidArgumentException('Truncated CBOR.');
        }

        $chunk = substr($data, $offset, $length);
        $offset += $length;

        return $chunk;
    }

    private static function text(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('CBOR text string is not UTF-8.');
        }

        return $text;
    }

    /**
     * @return list<mixed>
     */
    private static function items(string $data, int &$offset, int $count, int $depth, bool $build): array
    {
        // Every item takes a byte: a count beyond what is left is a lie, not an allocation to make.
        if ($count > (strlen($data) - $offset)) {
            throw new InvalidArgumentException('Truncated CBOR.');
        }

        $items = [];

        for ($i = 0; $i < $count; $i++) {
            // @mago-expect analysis:mixed-assignment
            $item = self::read($data, $offset, $depth + 1, $build);
            if ($build) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function map(string $data, int &$offset, int $count, int $depth, bool $build): array
    {
        if (($count * 2) > (strlen($data) - $offset)) {
            throw new InvalidArgumentException('Truncated CBOR.');
        }

        $map = [];

        for ($i = 0; $i < $count; $i++) {
            // @mago-expect analysis:mixed-assignment
            $key = self::read($data, $offset, $depth + 1, $build);

            if (!is_int($key) && !is_string($key)) {
                throw new InvalidArgumentException('A CBOR map key must be an integer or a string here.');
            }

            // @mago-expect analysis:mixed-assignment
            $value = self::read($data, $offset, $depth + 1, $build);
            if ($build) {
                $map[$key] = $value;
            }
        }

        return $map;
    }
}
