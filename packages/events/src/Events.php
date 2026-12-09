<?php

declare(strict_types=1);

namespace Plumber\Events;

use InvalidArgumentException;
use LogicException;
use Override;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

/**
 * PSR-14 events for an app. register() binds, unless the id is already registered, ListenerProviderInterface (a
 * ListenerProvider over the app's container) and EventDispatcherInterface (an EventDispatcher over that provider);
 * handlers and services then dispatch through an autowired EventDispatcherInterface.
 *
 * ```php
 * $app->extend($events = new Events());
 * $events->listen(UserRegistered::class, SendWelcomeEmail::class);
 * ```
 *
 * @phpstan-import-type Listener from ListenerProvider
 */
final class Events implements ExtensionInterface
{
    private ?Container $container = null;

    #[Override]
    public function register(App $app): void
    {
        $container = $app->container;
        $this->container = $container;

        if (!$container->has(ListenerProviderInterface::class)) {
            $container->instance(ListenerProviderInterface::class, new ListenerProvider($container));
        }

        if (!$container->has(EventDispatcherInterface::class)) {
            $container->set(
                EventDispatcherInterface::class,
                static fn(Container $c): EventDispatcher => new EventDispatcher($c->make(
                    ListenerProviderInterface::class,
                )),
            );
        }
    }

    /**
     * Registers an event listener.
     *
     * @param class-string $event a class or interface: the listener also hears subclasses and implementations
     * @param Listener $listener a callable, an invokable class or [class, method], the last two resolved from the
     *                           container on every dispatch (a static method is called as it is)
     *
     * @throws LogicException before register(), or when ListenerProviderInterface was bound to another provider:
     *                        register listeners there.
     * @throws InvalidArgumentException for an unknown event type or a listener that cannot be one, as
     *                                  {@see ListenerProvider::listen()}.
     */
    public function listen(string $event, callable|string|array $listener): static
    {
        if ($this->container === null) {
            throw new LogicException('Register the extension first: $app->extend($events).');
        }

        // @mago-expect analysis:mixed-assignment
        $provider = $this->container->get(ListenerProviderInterface::class);
        if (!$provider instanceof ListenerProvider) {
            throw new LogicException(
                'ListenerProviderInterface is bound to another provider: register listeners on it.',
            );
        }

        $provider->listen($event, $listener);

        return $this;
    }
}
