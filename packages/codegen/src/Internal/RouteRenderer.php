<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * What Routes needs to read a controller and write one `map()` line.
 *
 * @internal
 */
final class RouteRenderer
{
    private const string ATTRIBUTE = 'Plumber\\Routing\\Attribute\\Route';

    public static function line(string $class, string $method, \Plumber\Routing\Attribute\Route $spec): string
    {
        $verbs = array_map(static fn(\UnitEnum $verb): string => 'Method::' . $verb->name, $spec->methods);
        $line =
            '    $routes->map(['
            . implode(', ', $verbs)
            . '], '
            . var_export($spec->path, true)
            . ", [\\{$class}::class, '{$method}'])";
        if ($spec->middleware !== []) {
            $line .=
                '->middleware('
                . implode(', ', array_map(static fn(string $m): string => "\\{$m}::class", $spec->middleware))
                . ')';
        }

        if ($spec->name !== null) {
            $line .= '->name(' . var_export($spec->name, true) . ')';
        }

        return $line . ';';
    }

    /**
     * The class's own public methods with a #[Route], in declaration order.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<array{non-empty-string, ReflectionAttribute<\Plumber\Routing\Attribute\Route>}>
     */
    public static function attributes(ReflectionClass $class): array
    {
        if ($class->isAbstract() || $class->isEnum() || $class->isInterface() || $class->isTrait()) {
            return [];
        }

        $found = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->class !== $class->name) {
                continue;
            }

            foreach ($method->getAttributes(self::ATTRIBUTE) as $attribute) {
                /** @var non-empty-string $name */
                $name = $method->name;
                $found[] = [$name, $attribute];
            }
        }

        return $found;
    }

    /**
     * @param array{string, string} $a path and rendered line
     * @param array{string, string} $b
     */
    public static function byPath(array $a, array $b): int
    {
        return self::compare($a[0], $b[0]);
    }

    /** Orders paths so that, at the first segment where they differ, a literal comes before a {parameter}. */
    public static function compare(string $a, string $b): int
    {
        $left = explode('/', $a);
        $right = explode('/', $b);
        foreach ($left as $i => $segment) {
            $other = $right[$i] ?? null;
            if ($other === null) {
                return 1;
            }

            $rank = str_starts_with($segment, '{') <=> str_starts_with($other, '{');
            if ($rank !== 0) {
                return $rank;
            }

            if ($segment !== $other && !str_starts_with($segment, '{')) {
                return $segment <=> $other;
            }
        }

        return count($left) <=> count($right);
    }
}
