<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use BackedEnum;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;
use UnitEnum;

/**
 * What HandlerInvoker needs of a handler's parameters, read by reflection once.
 *
 * @internal
 *
 * @phpstan-type Param array{
 *     name: string,
 *     class: ?class-string,
 *     cast: list<string|array{class-string<BackedEnum>, bool}>,
 *     hasDefault: bool,
 *     default: mixed,
 *     lazyDefault: ?ReflectionParameter,
 *     nullable: bool,
 *     describe: string,
 * }
 */
final class HandlerPlan
{
    /**
     * The reflection read of one handler. A default value that is, or holds, an object (`new` in an initializer)
     * or can't be evaluated yet is read per call, as it must not be shared between requests: such a plan, with
     * the ReflectionParameter it keeps, is not cached.
     *
     * @return array{list<Param>, bool} the plan and whether it may be cached
     */
    public static function of(ReflectionFunctionAbstract $function): array
    {
        $cacheable = true;
        $plan = [];
        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();
            $default = null;
            $lazy = null;
            if ($parameter->isDefaultValueAvailable()) {
                try {
                    // @mago-expect analysis:mixed-assignment
                    $default = $parameter->getDefaultValue();
                } catch (Throwable) {
                    $lazy = $parameter;
                }

                if ($lazy === null && self::holdsObject($default)) {
                    [$default, $lazy] = [null, $parameter];
                }

                $cacheable = $cacheable && $lazy === null;
            }

            /** @var ?class-string $class */
            $class = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
            $plan[] = [
                'name' => $parameter->name,
                'class' => $class,
                'cast' => ParameterCaster::plan($type),
                'hasDefault' => $parameter->isDefaultValueAvailable(),
                'default' => $default,
                'lazyDefault' => $lazy,
                'nullable' => $type?->allowsNull() === true,
                'describe' => self::describe($parameter),
            ];
        }

        return [$plan, $cacheable];
    }

    /** An enum case is one shared object, so it is fine to keep. */
    private static function holdsObject(mixed $value): bool
    {
        return (
            is_array($value)
                ? array_any($value, self::holdsObject(...))
                : is_object($value) && !$value instanceof UnitEnum
        );
    }

    private static function describe(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        $class = $function instanceof ReflectionMethod ? $function->class . '::' : '';

        return "Parameter \${$parameter->name} of {$class}{$function->name}()";
    }
}
