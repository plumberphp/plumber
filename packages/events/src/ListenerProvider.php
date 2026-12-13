<?php

declare(strict_types=1);

namespace Plumber\Events;

use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use ReflectionClass;

/**
 * PSR-14 listeners keyed by event type: a listener registered for a class also hears its subclasses, one registered
 * for an interface every event implementing it. Listeners run in registration order, whatever type they were
 * registered for.
 *
 * A listener is a callable, an invokable class or a [class, method] pair; the two class forms are resolved from the
 * container on every dispatch, so the container decides whether they are shared. A [class, method] pair naming a
 * static method is an ordinary callable: it is called as it is, without the container.
 *
 * The listeners of each event class are collected once (until the next listen()), so a dispatch with nobody
 * listening is one array lookup. In worker mode, register listeners at boot.
 *
 * @phpstan-type Listener callable(object): mixed|class-string|array{class-string, non-empty-string}
 */
final class ListenerProvider implements ListenerProviderInterface
{
    /** @var list<array{class-string, Closure(object): mixed}> event type and listener, in registration order */
    private array $listeners = [];

    /** @var array<class-string, list<Closure(object): mixed>> the listeners of each event class dispatched so far */
    private array $resolved = [];

    public function __construct(
        private readonly ?ContainerInterface $container = null,
    ) {}

    /**
     * @param class-string $event a class or interface
     * @param Listener $listener
     *
     * @throws InvalidArgumentException for an unknown event type, a listener that is neither a callable, a class name
     *                                  nor a [class, method] pair, a class name without `__invoke`, or a class-based listener without a container.
     */
    public function listen(string $event, callable|string|array $listener): static
    {
        if (!class_exists($event) && !interface_exists($event)) {
            throw new InvalidArgumentException(
                "Unknown event type {$event}. Pass the name of a class or interface that can be autoloaded, written as Foo::class.",
            );
        }

        $this->listeners[] = [$event, $this->closure($listener)];
        $this->resolved = [];

        return $this;
    }

    #[Override]
    public function getListenersForEvent(object $event): iterable
    {
        // psr/event-dispatcher documents the return as "iterable[callable]", which the analyzer misreads.
        // @mago-expect analysis:invalid-return-statement
        return new ReflectionClass($event)->isAnonymous()
            ? $this->collect($event) // one class per instance: caching would grow without bound in a worker
            : ($this->resolved[$event::class] ??= $this->collect($event));
    }

    /**
     * @return list<Closure(object): mixed>
     */
    private function collect(object $event): array
    {
        $listeners = [];
        foreach ($this->listeners as [$type, $listener]) {
            if (!$event instanceof $type) {
                continue;
            }

            $listeners[] = $listener;
        }

        return $listeners;
    }

    /**
     * @param Listener $listener
     *
     * @return Closure(object): mixed
     */
    private function closure(callable|string|array $listener): Closure
    {
        // A static [class, method] is callable as it is; any other pair names a class for the container to build.
        $class = match (true) {
            is_string($listener) && class_exists($listener) => $listener,
            !is_callable($listener) && self::isPair($listener) => $listener[0],
            default => null,
        };
        if ($class === null) {
            is_callable($listener)
                || throw new InvalidArgumentException(sprintf(
                    'A listener must be a callable, an invokable class or [class, method]; got %s.',
                    is_string($listener) ? "\"{$listener}\" (not a class or a callable)" : get_debug_type($listener),
                ));

            return Closure::fromCallable($listener);
        }

        is_array($listener)
            || method_exists($class, '__invoke')
            || throw new InvalidArgumentException(
                "{$class} is not an invokable class: add a public __invoke(object \$event), or register [{$class}::class, 'method'].",
            );

        $container = $this->container ?? throw new InvalidArgumentException(
            'A class-based listener needs a container; pass a callable instead.',
        );
        $method = is_array($listener) ? $listener[1] : null;

        return static function (object $event) use ($container, $class, $method): mixed {
            // @mago-expect analysis:mixed-assignment
            $target = $method === null ? $container->get($class) : [$container->get($class), $method];

            return is_callable($target)
                ? $target($event)
                : throw new LogicException(
                    $method === null
                        ? "{$class} is not an invokable class: add a public __invoke(object \$event), or register [{$class}::class, 'method']."
                        : "{$class}::{$method}() is missing or not public; a listener method must be public.",
                );
        };
    }

    /**
     * Whether $listener has the shape of a [class, method] pair: a list of two strings. Checked at runtime because
     * the caller may ignore the Listener type.
     *
     * @phpstan-assert-if-true array{string, string} $listener
     */
    private static function isPair(mixed $listener): bool
    {
        return (
            is_array($listener)
            && array_is_list($listener)
            && count($listener) === 2
            && is_string($listener[0])
            && is_string($listener[1])
        );
    }
}
