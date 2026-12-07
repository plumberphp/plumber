<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Event;

use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

/**
 * PSR-14 listeners keyed by event type: a listener registered for a class also hears its subclasses, one registered
 * for an interface every event implementing it. Listeners run in registration order, whatever type they were
 * registered for.
 *
 * A listener is a callable, an invokable class or a [class, method] pair; the two class forms are resolved from the
 * container on every dispatch, so the container decides whether they are shared.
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
     * @throws InvalidArgumentException for an unknown event type, or a class-based listener without a container.
     */
    public function listen(string $event, callable|string|array $listener): static
    {
        if (!class_exists($event) && !interface_exists($event)) {
            throw new InvalidArgumentException("Unknown event type {$event}.");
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
        return $this->resolved[$event::class] ??= $this->collect($event);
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
        $class = match (true) {
            is_string($listener) && class_exists($listener) => $listener,
            is_array($listener) && is_string($listener[0]) => $listener[0],
            default => null,
        };
        if ($class === null) {
            return (
                is_callable($listener)
                    ? $listener(...)
                    : throw new InvalidArgumentException(
                        'A listener must be a callable, an invokable class or [class, method].',
                    )
            );
        }

        $container = $this->container ?? throw new InvalidArgumentException(
            'A class-based listener needs a container; pass a callable instead.',
        );
        $method = is_array($listener) ? $listener[1] : null;

        return static function (object $event) use ($container, $class, $method): mixed {
            // @mago-expect analysis:mixed-assignment
            $target = $method === null ? $container->get($class) : [$container->get($class), $method];

            return is_callable($target)
                ? $target($event)
                : throw new LogicException("{$class} has no listener method " . ($method ?? '__invoke') . '.');
        };
    }
}
