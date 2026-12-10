<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use Plumber\Codegen\Actions;
use Plumber\Codegen\Error\GenerationFailed;
use ReflectionClass;
use ReflectionMethod;

/**
 * @internal
 */
final class Renderer
{
    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionMethod>
     */
    public static function methods(ReflectionClass $class): array
    {
        $methods = array_filter(
            $class->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn(ReflectionMethod $m): bool => (
                $m->class === $class->name
                && !$m->isStatic()
                && !str_starts_with($m->name, '__')
            ),
        );
        usort($methods, static fn(ReflectionMethod $a, ReflectionMethod $b): int => $a->name <=> $b->name);

        return $methods;
    }

    /**
     * @param ReflectionClass<object> $class
     */
    public static function render(string $namespace, string $name, ReflectionClass $class): GenerationFailed|string
    {
        $constants = '';
        foreach (self::methods($class) as $method) {
            if (strtolower($method->name) === 'class') {
                return new GenerationFailed("{$class->name}::class() can't be a constant name.");
            }

            $constants .=
                "\n    /** @var array{class-string<\\{$class->name}>, '{$method->name}'} */\n"
                . "    public const array {$method->name} = [\\{$class->name}::class, '{$method->name}'];\n";
        }

        return (
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n/**\n * "
            . Actions::MARKER
            . ": do not edit, run it again.\n */\nfinal class {$name}\n{{$constants}}\n"
        );
    }
}
