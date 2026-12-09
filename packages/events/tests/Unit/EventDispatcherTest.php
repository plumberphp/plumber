<?php

declare(strict_types=1);

use Plumber\Events\EventDispatcher;
use Plumber\Events\ListenerProvider;
use Plumber\Events\Tests\Support\Fixture\Event\UserRegistered;
use Plumber\Events\Tests\Support\Fixture\Event\Vetoable;
use Psr\EventDispatcher\ListenerProviderInterface;

describe('EventDispatcher', function (): void {
    it('returns the very event it was given, listened to or not', function (): void {
        $event = new UserRegistered();
        $dispatcher = new EventDispatcher(new ListenerProvider());

        expect($dispatcher->dispatch($event))->toBe($event);
    });

    it('calls every listener in order with the event, which listeners may change', function (): void {
        $provider = new ListenerProvider()
            ->listen(UserRegistered::class, static function (UserRegistered $e): void {
                $e->heardBy[] = 'one';
            })
            ->listen(UserRegistered::class, static function (UserRegistered $e): void {
                $e->heardBy[] = 'two';
            });

        $event = new EventDispatcher($provider)->dispatch(new UserRegistered());

        expect($event->heardBy)->toBe(['one', 'two']);
    });

    it('stops once a stoppable event says so, asking before every listener', function (): void {
        $provider = new ListenerProvider()
            ->listen(Vetoable::class, static function (Vetoable $e): void {
                $e->heardBy[] = 'one';
            })
            ->listen(Vetoable::class, static function (Vetoable $e): void {
                $e->heardBy[] = 'two';
                $e->stopped = true;
            })
            ->listen(Vetoable::class, static function (Vetoable $e): void {
                $e->heardBy[] = 'three';
            });

        $event = new EventDispatcher($provider)->dispatch(new Vetoable());

        expect($event->heardBy)->toBe(['one', 'two'])
            ->and($event->asked)->toBe(3);
    });

    it('calls no listener for an event stopped before dispatch', function (): void {
        $provider = new ListenerProvider()->listen(Vetoable::class, static function (Vetoable $e): void {
            $e->heardBy[] = 'one';
        });
        $event = new Vetoable();
        $event->stopped = true;

        expect(new EventDispatcher($provider)->dispatch($event)->heardBy)->toBe([]);
    });

    it('lets a listener exception propagate, skipping the remaining listeners', function (): void {
        $later = false;
        $provider = new ListenerProvider()
            ->listen(UserRegistered::class, static fn() => throw new RuntimeException('mail server down'))
            ->listen(UserRegistered::class, static function () use (&$later): void {
                $later = true;
            });

        expect(fn(): object => new EventDispatcher($provider)->dispatch(new UserRegistered()))
            ->toThrow(RuntimeException::class, 'mail server down')
            ->and($later)->toBeFalse();
    });

    it('lets a listener dispatch an event of the same class, each dispatch walking its own listeners', function (): void {
        $log = [];
        $dispatcher = null;
        $provider = new ListenerProvider()
            ->listen(UserRegistered::class, static function (UserRegistered $e) use (&$log, &$dispatcher): void {
                $log[] = 'first:' . count($e->heardBy);
                if ($e->heardBy === []) {
                    $nested = new UserRegistered();
                    $nested->heardBy[] = 'nested';
                    $dispatcher->dispatch($nested);
                }
            })
            ->listen(UserRegistered::class, static function (UserRegistered $e) use (&$log): void {
                $log[] = 'second:' . count($e->heardBy);
            });
        $dispatcher = new EventDispatcher($provider);

        $dispatcher->dispatch(new UserRegistered());

        expect($log)->toBe(['first:0', 'first:1', 'second:1', 'second:0']);
    });

    it('hears a listener registered during a dispatch from the next dispatch on', function (): void {
        $provider = new ListenerProvider();
        $registered = false;
        $provider->listen(UserRegistered::class, static function (UserRegistered $e) use ($provider, &$registered): void {
            $e->heardBy[] = 'early';
            if ($registered) {
                return;
            }

            $registered = true;
            $provider->listen(UserRegistered::class, static function (UserRegistered $e): void {
                $e->heardBy[] = 'late';
            });
        });
        $dispatcher = new EventDispatcher($provider);

        expect($dispatcher->dispatch(new UserRegistered())->heardBy)->toBe(['early'])
            ->and($dispatcher->dispatch(new UserRegistered())->heardBy)->toBe(['early', 'late']);
    });

    it('works with any PSR-14 listener provider, generators included', function (): void {
        $provider = new class implements ListenerProviderInterface {
            public function getListenersForEvent(object $event): iterable
            {
                yield static function (UserRegistered $e): void {
                    $e->heardBy[] = 'from a generator';
                };
            }
        };

        expect(new EventDispatcher($provider)->dispatch(new UserRegistered())->heardBy)->toBe(['from a generator']);
    });
});
