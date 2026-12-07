<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Container;

use Closure;
use NandorDudas\Plumber\Container\Exception\ContainerException;
use NandorDudas\Plumber\Container\Exception\NotFoundException;
use Override;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * A small PSR-11 container with constructor autowiring.
 *
 * set() services are shared: in worker mode they live across requests, so never register per-request state
 * as shared. factory() services and autowired classes are built fresh on every get().
 */
final class Container implements ContainerInterface
{
    /** @var array<string, array{Closure(self): mixed, bool}> id => [factory, shared] */
    private array $definitions = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, true> ids being built right now, in order */
    private array $resolving = [];

    public function __construct()
    {
        $this->instance(self::class, $this);
        $this->instance(ContainerInterface::class, $this);
    }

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

    public function instance(string $id, mixed $value): void
    {
        unset($this->definitions[$id]);
        $this->instances[$id] = $value;
    }

    /**
     * True for registered ids and for classes that can be autowired (so not for interfaces, abstract classes
     * or enums without a binding).
     */
    #[Override]
    public function has(string $id): bool
    {
        return (
            array_key_exists($id, $this->instances)
            || array_key_exists($id, $this->definitions)
            || class_exists($id) && new ReflectionClass($id)->isInstantiable()
        );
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

    private function autowire(string $class): object
    {
        if (!class_exists($class)) {
            throw NotFoundException::for($class);
        }

        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            throw new ContainerException(sprintf('%s is not instantiable; register a binding for it.', $class));
        }

        $arguments = array_map(
            fn(ReflectionParameter $parameter): mixed => $this->resolveParameter($class, $parameter),
            array_filter(
                $reflection->getConstructor()?->getParameters() ?? [],
                static fn(ReflectionParameter $parameter): bool => !$parameter->isVariadic(),
            ),
        );

        return (
            $reflection->newInstanceArgs(array_values($arguments)) ?? throw new ContainerException(sprintf(
                'Could not instantiate %s.',
                $class,
            ))
        );
    }

    /**
     * A class-typed parameter comes from the container, then its default value. Null only for a builtin nullable
     * type: a missing binding for `?LoggerInterface $logger` is a configuration error, not a null dependency (write
     * `= null` to make it optional).
     */
    private function resolveParameter(string $class, ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $dependency = $type->getName();

            if ($this->has($dependency)) {
                return $this->get($dependency);
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($type?->allowsNull() === true && !($type instanceof ReflectionNamedType && !$type->isBuiltin())) {
            return null;
        }

        throw new ContainerException(sprintf(
            'Cannot autowire %s::__construct(): parameter $%s (%s) %s.',
            $class,
            $parameter->getName(),
            $type === null ? 'no type' : (string) $type,
            $type instanceof ReflectionNamedType && !$type->isBuiltin()
                ? 'has no binding and is not instantiable'
                : 'is not a class and has no default value',
        ));
    }
}
