<?php

declare(strict_types=1);

use NandorDudas\Plumber\Event\EventDispatcher;
use NandorDudas\Plumber\Event\ListenerProvider;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserRegistered;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\Vetoable;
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
