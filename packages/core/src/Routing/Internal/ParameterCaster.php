<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use BackedEnum;
use NandorDudas\Plumber\Http\Exception\HttpException;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * Converts a route parameter to the type a handler declares for it.
 *
 * @internal
 */
final class ParameterCaster
{
    private const string INT = '/^(?:0|-?[1-9][0-9]*)$/D';

    private const string FLOAT = '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D';

    /**
     * Only canonical spellings convert: "42" is an int, "042", "+42", " 42" and "-0" are not. A union type takes the
     * first member the value fits, string included.
     *
     * @throws HttpException 404 when the value doesn't fit the type: no such resource.
     */
    public static function cast(string $value, ?ReflectionType $type): mixed
    {
        $names = match (true) {
            $type instanceof ReflectionNamedType => [$type->getName()],
            $type instanceof ReflectionUnionType => array_map(
                static fn(ReflectionType $member): string => (string) $member,
                $type->getTypes(),
            ),
            default => ['string'],
        };

        foreach ($names as $name) {
            $cast = match (true) {
                $name === 'string', $name === 'mixed' => $value,
                $name === 'int' => self::int($value),
                $name === 'float' => preg_match(self::FLOAT, $value) === 1
                    ? filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE)
                    : null,
                $name === 'bool' => match ($value) {
                    'true', '1' => true,
                    'false', '0' => false,
                    default => null,
                },
                is_subclass_of($name, BackedEnum::class) => self::enum($name, $value),
                default => null,
            };
            if ($cast !== null && (!is_float($cast) || is_finite($cast))) {
                return $cast;
            }
        }

        throw new HttpException(404);
    }

    private static function int(string $value): ?int
    {
        return preg_match(self::INT, $value) === 1
            ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : null;
    }

    /**
     * @param class-string<BackedEnum> $enum
     */
    private static function enum(string $enum, string $value): ?BackedEnum
    {
        $key = (string) new ReflectionEnum($enum)->getBackingType() === 'int' ? self::int($value) : $value;

        return $key === null ? null : $enum::tryFrom($key);
    }
}
