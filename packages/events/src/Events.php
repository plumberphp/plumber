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
 * PSR-14 events for an app. register() binds, unless the id is already bound, ListenerProviderInterface (a
 * ListenerProvider over the app's container) and EventDispatcherInterface (an EventDispatcher over that provider);
 * handlers and services then dispatch through an autowired EventDispatcherInterface.
 *
 * ```php
 * $app->extend(new Events()->listen(UserRegistered::class, SendWelcomeEmail::class));
 * ```
 *
 * @phpstan-import-type Listener from ListenerProvider
 */
final class Events implements ExtensionInterface
{
    private ?Container $container = null;

    /** @var list<array{class-string, Listener}> what listen() was given before register() */
    private array $pending = [];

    /**
     * @throws LogicException when ListenerProviderInterface is bound to another provider and listen() was called
     *                        before: register those listeners there.
     * @throws InvalidArgumentException for a listener given before that the provider refuses, as
     *                                  {@see ListenerProvider::listen()}.
     */
    #[Override]
    public function register(App $app): void
    {
        $container = $app->container;
        $this->container = $container;
        $container->fallback([
            ListenerProviderInterface::class => static fn(Container $c): ListenerProvider => new ListenerProvider($c),
            EventDispatcherInterface::class => static fn(Container $c): EventDispatcher => new EventDispatcher($c->make(
                ListenerProviderInterface::class,
            )),
        ]);

        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$event, $listener]) {
            $this->listen($event, $listener);
        }
    }

    /**
     * Registers an event listener. Before register() it is kept, and handed to the provider by register().
     *
     * @param class-string $event a class or interface: the listener also hears subclasses and implementations
     * @param Listener $listener a callable, an invokable class or [class, method], the last two resolved from the
     *                           container on every dispatch (a static method is called as it is)
     *
     * @throws LogicException when ListenerProviderInterface is bound to another provider: register listeners there.
     * @throws InvalidArgumentException for an unknown event type or a listener that cannot be one, as
     *                                  {@see ListenerProvider::listen()}; before register(), from register().
     */
    public function listen(string $event, callable|string|array $listener): static
    {
        if ($this->container === null) {
            $this->pending[] = [$event, $listener];

            return $this;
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
