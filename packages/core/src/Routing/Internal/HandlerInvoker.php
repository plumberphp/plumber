<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use Closure;
use LogicException;
use Plumber\Container\Container;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Routing\RouteDefinition;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionFunction;
use ReflectionMethod;
use WeakMap;

/**
 * Calls a route handler and turns its return value into a response (Responder::from). Arguments, per parameter:
 * the request by type, the route parameter of that name (cast to the declared int/float/bool/backed enum type,
 * canonical spellings only; a value that doesn't fit is a 404), a class or interface bound in the container, then the
 * default value, then an autowired class, then null. Another PSR-11 container can't tell a binding from an autowirable
 * class, so with one of those has() alone decides.
 *
 * Reflection runs once per handler, not per request: the parameter plan of a closure lives in a WeakMap keyed by
 * the closure (it goes with the closure), that of a controller method under "class::method" of the registered
 * handler. Both are per invoker and bounded by the route table; nothing from a request is a key.
 *
 * @phpstan-import-type Handler from RouteDefinition
 * @phpstan-import-type Param from HandlerPlan
 *
 * @internal
 */
final class HandlerInvoker
{
    /** @var WeakMap<Closure, list<Param>> */
    private readonly WeakMap $closures;

    /** @var array<string, list<Param>> */
    private array $methods = [];

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly Responder $responder,
    ) {
        $this->closures = new WeakMap();
    }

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
        if ($handler instanceof Closure) {
            $plan = $this->closures[$handler] ?? null;
            if ($plan === null) {
                [$plan, $cacheable] = HandlerPlan::of(new ReflectionFunction($handler));
                if ($cacheable) {
                    $this->closures[$handler] = $plan;
                }
            }

            return $this->responder->from($handler(...$this->arguments($plan, $request, $params)));
        }

        [$class, $method] = is_array($handler) ? $handler : [$handler, '__invoke'];
        $instance = $this->container->get($class);
        if (!is_object($instance) || !method_exists($instance, $method)) {
            throw new LogicException("{$class}::{$method}() does not exist.");
        }

        $key = $instance::class . '::' . $method;
        $plan = $this->methods[$key] ?? null;
        if ($plan === null) {
            $reflection = new ReflectionMethod($instance, $method);
            if (!$reflection->isPublic()) {
                throw new LogicException("{$class}::{$method}() does not exist.");
            }

            [$plan, $cacheable] = HandlerPlan::of($reflection);
            if ($cacheable) {
                $this->methods[$key] = $plan;
            }
        }

        // @mago-expect analysis:string-member-selector
        return $this->responder->from($instance->{$method}(...$this->arguments($plan, $request, $params)));
    }

    /**
     * @param list<Param> $plan
     * @param array<string, string> $params
     *
     * @return array<string, mixed>
     */
    private function arguments(array $plan, ServerRequestInterface $request, array $params): array
    {
        $arguments = [];
        foreach ($plan as $parameter) {
            $name = $parameter['name'];
            $class = $parameter['class'];

            $arguments[$name] = match (true) {
                $class !== null && $request instanceof $class => $request,
                array_key_exists($name, $params) => ParameterCaster::castTo($params[$name], $parameter['cast']),
                $class !== null && $this->fromContainer($class, $parameter['hasDefault']) => $this->container->get(
                    $class,
                ),
                $parameter['hasDefault'] => $parameter['lazyDefault']?->getDefaultValue() ?? $parameter['default'],
                $parameter['nullable'] => null,
                default => throw new LogicException(
                    $parameter['describe']
                    . " cannot be resolved. Name it after a route parameter ({{$name}} in the path), bind its class in the container, or give it a default value.",
                ),
            };
        }

        return $arguments;
    }

    /** The container's own rule (see Container::bound()): a binding wins, then the default, then autowiring. */
    private function fromContainer(string $class, bool $hasDefault): bool
    {
        if ($hasDefault && $this->container instanceof Container) {
            return $this->container->bound($class);
        }

        return $this->container->has($class);
    }
}
