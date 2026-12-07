<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing;

use BackedEnum;
use Closure;
use LogicException;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Responder;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionEnum;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Calls a route handler and turns its return value into a response (Responder::from). Arguments, per parameter:
 * the route parameter of that name (cast to the declared int/float/bool/backed enum type; a value that doesn't
 * fit is a 404), the request by type, a class from the container, then the default value, then null.
 *
 * @phpstan-import-type Handler from Route
 */
final readonly class HandlerInvoker
{
    public function __construct(
        private ContainerInterface $container,
        private Responder $responder,
    ) {}

    /**
     * @param Handler $handler
     * @param array<string, string> $params
     *
     * @throws HttpException 404 when a route parameter doesn't fit its declared type.
     * @throws LogicException when an argument can't be resolved or the handler doesn't exist.
     */
    public function invoke(
        Closure|array|string $handler,
        ServerRequestInterface $request,
        array $params,
    ): ResponseInterface {
        $handler = $this->resolve($handler);

        return $this->responder->from($handler(...$this->arguments($handler, $request, $params)));
    }

    /**
     * @param Handler $handler
     */
    private function resolve(Closure|array|string $handler): Closure
    {
        if ($handler instanceof Closure) {
            return $handler;
        }

        [$class, $method] = is_array($handler) ? $handler : [$handler, '__invoke'];
        $instance = $this->container->get($class);

        return is_object($instance) && method_exists($instance, $method)
            ? new ReflectionMethod($instance, $method)->getClosure($instance)
            : throw new LogicException("{$class}::{$method}() does not exist.");
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, mixed>
     */
    private function arguments(Closure $handler, ServerRequestInterface $request, array $params): array
    {
        $arguments = [];
        foreach (new ReflectionFunction($handler)->getParameters() as $parameter) {
            $type = $parameter->getType();
            $class = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;

            $arguments[$parameter->name] = match (true) {
                $class !== null && $request instanceof $class => $request,
                array_key_exists($parameter->name, $params) => self::cast($params[$parameter->name], $type),
                $class !== null && $this->container->has($class) => $this->container->get($class),
                $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
                $type?->allowsNull() === true => null,
                default => throw new LogicException(self::describe($parameter) . ' cannot be resolved.'),
            };
        }

        return $arguments;
    }

    private static function describe(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        $class = $function instanceof ReflectionMethod ? $function->class . '::' : '';

        return "Parameter \${$parameter->name} of {$class}{$function->name}()";
    }

    /**
     * @throws HttpException 404 when the value doesn't fit the type: no such resource.
     */
    private static function cast(string $value, ?\ReflectionType $type): mixed
    {
        $name = $type instanceof ReflectionNamedType ? $type->getName() : 'string';

        return (
            match (true) {
                $name === 'int' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                $name === 'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
                $name === 'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE),
                is_subclass_of($name, BackedEnum::class) => self::enum($name, $value),
                default => $value,
            } ?? throw new HttpException(404)
        );
    }

    /**
     * @param class-string<BackedEnum> $enum
     */
    private static function enum(string $enum, string $value): ?BackedEnum
    {
        $key = (string) new ReflectionEnum($enum)->getBackingType() === 'int'
            ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : $value;

        return $key === null ? null : $enum::tryFrom($key);
    }
}
