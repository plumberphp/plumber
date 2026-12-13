<?php

declare(strict_types=1);

namespace Plumber\Routing;

use Closure;
use LogicException;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Routing\Internal\ParameterCaster;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Calls a route handler and turns its return value into a response (Responder::from). Arguments, per parameter:
 * the request by type, the route parameter of that name (cast to the declared int/float/bool/backed enum type,
 * canonical spellings only; a value that doesn't fit is a 404), a class or interface from the container, then the default value, then null.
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

        if (is_object($instance) && method_exists($instance, $method)) {
            $reflection = new ReflectionMethod($instance, $method);

            if ($reflection->isPublic()) {
                return $reflection->getClosure($instance);
            }
        }

        throw new LogicException("{$class}::{$method}() does not exist.");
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
                array_key_exists($parameter->name, $params) => ParameterCaster::cast($params[$parameter->name], $type),
                $class !== null && $this->container->has($class) => $this->container->get($class),
                $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
                $type?->allowsNull() === true => null,
                default => throw new LogicException(
                    self::describe($parameter)
                        . " cannot be resolved. Name it after a route parameter ({{$parameter->name}} in the path), bind its class in the container, or give it a default value.",
                ),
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
}
