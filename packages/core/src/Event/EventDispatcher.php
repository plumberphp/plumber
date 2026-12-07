<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Event;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * PSR-14 dispatcher: calls each listener in turn, synchronously, and returns the event it was given. A stoppable
 * event is asked before every listener, the first included; a listener's exception propagates to the caller and
 * the remaining listeners don't run.
 */
final readonly class EventDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private ListenerProviderInterface $listeners,
    ) {}

    /**
     * @return object the event given
     */
    #[Override]
    public function dispatch(object $event): object
    {
        $stoppable = $event instanceof StoppableEventInterface;
        // psr/event-dispatcher documents the return as "iterable[callable]", which the analyzer misreads.
        // @mago-expect analysis:docblock-type-mismatch
        /** @var iterable<callable(object): mixed> $listeners */
        $listeners = $this->listeners->getListenersForEvent($event);
        foreach ($listeners as $listener) {
            if ($stoppable && $event->isPropagationStopped()) {
                break;
            }

            $listener($event);
        }

        return $event;
    }
}
