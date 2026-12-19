<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use BackedEnum;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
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

    // A union's members, narrowest first: PHP reorders them ("int|string" reflects as "string|int").
    private const array ORDER = ['int' => 0, 'float' => 1, 'bool' => 2, 'string' => 4, 'mixed' => 5];

    /**
     * Only canonical spellings convert: "42" is an int, "042", "+42", " 42" and "-0" are not. A union type takes the
     * narrowest member the value fits: int, float, bool, a backed enum, then string.
     *
     * @throws HttpException 404 when the value doesn't fit the type: no such resource.
     */
    public static function cast(string $value, ?ReflectionType $type): mixed
    {
        return self::castTo($value, self::plan($type));
    }

    /**
     * What cast() needs of a declared type, read by reflection once: the member type names, narrowest first, a
     * backed enum as [class, whether it is int-backed]. Holds no reflection object.
     *
     * @return list<string|array{class-string<BackedEnum>, bool}>
     */
    public static function plan(?ReflectionType $type): array
    {
        $names = match (true) {
            $type instanceof ReflectionNamedType => [$type->getName()],
            $type instanceof ReflectionUnionType => array_map(
                static fn(ReflectionType $member): string => (string) $member,
                $type->getTypes(),
            ),
            default => ['string'],
        };
        usort($names, static fn(string $a, string $b): int => (self::ORDER[$a] ?? 3) <=> (self::ORDER[$b] ?? 3));

        return array_map(
            /** @return string|array{class-string<BackedEnum>, bool} */
            static fn(string $name): string|array => (
                !array_key_exists($name, self::ORDER) && is_subclass_of($name, BackedEnum::class)
                    ? [$name, (string) new ReflectionEnum($name)->getBackingType() === 'int']
                    : $name
            ),
            $names,
        );
    }

    /**
     * @param list<string|array{class-string<BackedEnum>, bool}> $plan from plan()
     *
     * @throws HttpException 404 when the value doesn't fit the type: no such resource.
     */
    public static function castTo(string $value, array $plan): mixed
    {
        foreach ($plan as $name) {
            $cast = match (true) {
                is_array($name) => ($key = $name[1] ? self::int($value) : $value) === null
                    ? null
                    : $name[0]::tryFrom($key),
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
                default => null,
            };
            if ($cast !== null && (!is_float($cast) || is_finite($cast))) {
                return $cast;
            }
        }

        throw new HttpException(Status::NotFound);
    }

    private static function int(string $value): ?int
    {
        return preg_match(self::INT, $value) === 1
            ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : null;
    }
}
