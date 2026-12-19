<?php

declare(strict_types=1);

namespace Plumber\Container;

use Closure;
use Override;
use Plumber\Container\Exception\ContainerException;
use Plumber\Container\Exception\NotFoundException;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;

/**
 * A small PSR-11 container with constructor autowiring.
 *
 * set() services are shared: in worker mode they live across requests, so never register per-request state
 * as shared. factory() services and autowired classes are built fresh on every get().
 *
 * A class-typed constructor parameter gets its binding, else its default value, else an autowired instance:
 * `DateTimeZone $zone = new DateTimeZone('UTC')` keeps its default until something binds DateTimeZone.
 */
// Bindings, autowiring and answering for itself without a self-reference: one resolver, branching by nature.
// @mago-expect lint:cyclomatic-complexity
final class Container implements ContainerInterface
{
    /** @var array<string, array{Closure(self): mixed, bool}> id => [factory, shared] */
    private array $definitions = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, true> ids being built right now, in order */
    private array $resolving = [];

    /** @var array<string, bool> id => is an instantiable class; keys are declared classes and interfaces, so the map is bounded */
    private array $instantiable = [];

    /**
     * Constructor plans, read once per class by reflection: name, class dependency, has a default, takes null, type.
     *
     * @var array<string, list<array{string, ?string, bool, bool, string}>>
     */
    private array $plans = [];

    /** The ids the container answers with itself, unless they are bound to something else. */
    private const array SELF = [self::class => true, ContainerInterface::class => true];

    /**
     * Registers a shared service: the factory runs once, on first get().
     *
     * @param Closure(self): mixed $factory
     */
    public function set(string $id, Closure $factory): void
    {
        unset($this->instances[$id]);
        $this->definitions[$id] = [$factory, true];
    }

    /**
     * Registers a service built anew on every get().
     *
     * @param Closure(self): mixed $factory
     */
    public function factory(string $id, Closure $factory): void
    {
        unset($this->instances[$id]);
        $this->definitions[$id] = [$factory, false];
    }

    /**
     * Answers `$id` with whatever `$target` resolves to, so it shares the target's lifetime: bind an interface to
     * its implementation without a closure.
     *
     * @param class-string|string $target
     */
    public function bind(string $id, string $target): void
    {
        $this->factory($id, static fn(self $container): mixed => $container->get($target));
    }

    /**
     * Makes an autowired class shared: built once, on first get(), like set().
     */
    public function share(string $id): void
    {
        $this->set($id, static fn(self $container): object => $container->autowire($id));
    }

    /**
     * Registers shared factories, like set(), for the ids that have no binding yet: the defaults of an extension,
     * which an application binds its own over by binding before extend(). Each factory runs once, on first get(),
     * so a default nobody asks for is never built. Unlike has(), an autowirable class does not count as bound, so
     * the check never loads or reflects on anything.
     *
     * @param array<string, Closure(self): mixed> $factories
     */
    public function fallback(array $factories): void
    {
        // Every id bound() knows is left out: an instance, a definition, or the container itself.
        $this->definitions += array_map(
            /**
             * @param Closure(self): mixed $factory
             *
             * @return array{Closure(self): mixed, bool}
             */
            static fn(Closure $factory): array => [$factory, true],
            array_diff_key($factories, $this->instances, $this->definitions, self::SELF),
        );
    }

    /**
     * @internal App's own defaults: built already (one HttpFactory answers all six PSR-17 ids) and needed by every
     * request. Registered like fallback(), for the ids that have no binding yet, but as instances, so a request in
     * classic mode, which builds the app, makes no factory call for them.
     *
     * @param array<string, object> $instances
     */
    public function fallbackInstances(array $instances): void
    {
        $this->instances += array_diff_key($instances, $this->definitions, self::SELF);
    }

    public function instance(string $id, mixed $value): void
    {
        unset($this->definitions[$id]);
        $this->instances[$id] = $value;
    }

    /**
     * @internal whether $id has a binding or is the container itself. Unlike has(), a class that would only be
     * autowired doesn't count: a parameter's default beats autowiring, here and in route handlers.
     */
    public function bound(string $id): bool
    {
        return (
            array_key_exists($id, $this->instances)
            || array_key_exists($id, $this->definitions)
            || array_key_exists($id, self::SELF)
        );
    }

    /**
     * True for registered ids and for classes that can be autowired (so not for interfaces, abstract classes
     * or enums without a binding).
     */
    #[Override]
    public function has(string $id): bool
    {
        return $this->bound($id) || ($this->instantiable[$id] ?? $this->probe($id));
    }

    /** Only declared classes and interfaces are cached, so a made-up id cannot grow the map. */
    private function probe(string $id): bool
    {
        // An interface is never instantiable: no reflection for it (the PSR defaults App checks are all interfaces).
        if (interface_exists($id)) {
            return $this->instantiable[$id] = false;
        }

        if (!class_exists($id)) {
            return false;
        }

        return $this->instantiable[$id] = new ReflectionClass($id)->isInstantiable();
    }

    /**
     * @throws NotFoundException
     * @throws ContainerException
     */
    #[Override]
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        // The container answers for itself without holding itself: a self-reference would keep it, and everything
        // it built, alive until the cycle collector runs, instead of freeing it with its last reference.
        if (array_key_exists($id, self::SELF) && !array_key_exists($id, $this->definitions)) {
            return $this;
        }

        if (array_key_exists($id, $this->resolving)) {
            throw new ContainerException(sprintf(
                'Circular dependency: %s -> %s.',
                implode(' -> ', array_keys($this->resolving)),
                $id,
            ));
        }

        $this->resolving[$id] = true;

        try {
            if (array_key_exists($id, $this->definitions)) {
                [$factory, $shared] = $this->definitions[$id];
                // @mago-expect analysis:mixed-assignment
                $value = $factory($this);

                if ($shared) {
                    $this->instances[$id] = $value;
                }

                return $value;
            }

            return $this->autowire($id);
        } finally {
            unset($this->resolving[$id]);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     *
     * @throws NotFoundException
     * @throws ContainerException
     */
    public function make(string $id): object
    {
        // @mago-expect analysis:mixed-assignment
        $value = $this->get($id);

        return $value instanceof $id
            ? $value
            : throw new ContainerException(sprintf('Service "%s" resolved to %s.', $id, get_debug_type($value)));
    }

    /**
     * A class-typed parameter comes from its binding, then its default value, then autowiring. Null only for a
     * builtin nullable type: a missing binding for `?LoggerInterface $logger` is a configuration error, not a null
     * dependency (write `= null` to make it optional).
     */
    private function autowire(string $class): object
    {
        $arguments = [];
        foreach ($this->plans[$class] ??= self::plan($class) as [$name, $dependency, $optional, $nullable, $type]) {
            // A shared service is the common case: take it without the has() + get() round trip.
            if ($dependency !== null && array_key_exists($dependency, $this->instances)) {
                $arguments[$name] = $this->instances[$dependency];
                continue;
            }

            if ($dependency !== null && $this->bound($dependency)) {
                $arguments[$name] = $this->get($dependency);
                continue;
            }

            if ($optional) {
                continue; // left out, so PHP fills in the default: `= new Clock()` is a fresh object every time
            }

            if ($dependency !== null && $this->has($dependency)) {
                $arguments[$name] = $this->get($dependency);
                continue;
            }

            $arguments[$name] = $nullable
                ? null
                : throw new ContainerException(sprintf(
                    'Cannot autowire %s::__construct(): parameter $%s (%s) %s.',
                    $class,
                    $name,
                    $type,
                    $dependency !== null
                        ? 'has no binding and is not instantiable'
                        : 'is not a class and has no default value',
                ));
        }

        // plan() has checked that $class is an instantiable class.
        // @mago-expect analysis:unknown-class-instantiation
        return new $class(...$arguments);
    }

    /**
     * @return list<array{string, ?string, bool, bool, string}>
     *
     * @throws NotFoundException
     * @throws ContainerException
     */
    private static function plan(string $class): array
    {
        if (!class_exists($class)) {
            throw NotFoundException::for($class);
        }

        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            throw new ContainerException(sprintf('%s is not instantiable; register a binding for it.', $class));
        }

        $plan = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }

            $type = $parameter->getType();
            $dependency = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
            $plan[] = [
                $parameter->getName(),
                $dependency,
                $parameter->isDefaultValueAvailable(),
                $dependency === null && $type?->allowsNull() === true,
                $type === null ? 'no type' : (string) $type,
            ];
        }

        return $plan;
    }
}
