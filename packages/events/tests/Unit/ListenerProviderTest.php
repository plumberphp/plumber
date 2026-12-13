<?php

declare(strict_types=1);

use Plumber\Container\Container;
use Plumber\Container\Exception\ContainerException;
use Plumber\Container\Exception\NotFoundException;
use Plumber\Events\ListenerProvider;
use Plumber\Events\Tests\Support\Fixture\Event\AuditableEvent;
use Plumber\Events\Tests\Support\Fixture\Event\AuditTrail;
use Plumber\Events\Tests\Support\Fixture\Event\HiddenListener;
use Plumber\Events\Tests\Support\Fixture\Event\Mailbox;
use Plumber\Events\Tests\Support\Fixture\Event\NotAListener;
use Plumber\Events\Tests\Support\Fixture\Event\SendWelcomeEmail;
use Plumber\Events\Tests\Support\Fixture\Event\StaticAudit;
use Plumber\Events\Tests\Support\Fixture\Event\UserDeleted;
use Plumber\Events\Tests\Support\Fixture\Event\UserEvent;
use Plumber\Events\Tests\Support\Fixture\Event\UserRegistered;

/**
 * @return list<string> what each listener of $event reports when called
 */
function eventsHeard(ListenerProvider $provider, object $event): array
{
    $heard = [];
    foreach ($provider->getListenersForEvent($event) as $listener) {
        $heard[] = $listener($event);
    }

    return $heard;
}

describe('ListenerProvider', function (): void {
    it('has no listeners for an event nobody listens to', function (): void {
        expect(new ListenerProvider()->getListenersForEvent(new UserRegistered()))->toBe([]);
    });

    it('returns the listeners of the exact class, in registration order', function (): void {
        $provider = new ListenerProvider()
            ->listen(UserRegistered::class, static fn(): string => 'first')
            ->listen(UserDeleted::class, static fn(): string => 'other event')
            ->listen(UserRegistered::class, static fn(): string => 'second');

        expect(eventsHeard($provider, new UserRegistered()))->toBe(['first', 'second']);
    });

    it('lets a listener of a parent class or an interface hear the event, keeping registration order', function (): void {
        $provider = new ListenerProvider()
            ->listen(AuditableEvent::class, static fn(): string => 'interface')
            ->listen(UserRegistered::class, static fn(): string => 'class')
            ->listen(UserEvent::class, static fn(): string => 'parent');

        expect(eventsHeard($provider, new UserRegistered()))->toBe(['interface', 'class', 'parent'])
            ->and(eventsHeard($provider, new UserDeleted()))->toBe(['parent'])
            ->and(eventsHeard($provider, new stdClass()))->toBe([]);
    });

    it('accepts any callable: closure, invokable object, first-class callable, function name', function (): void {
        $invokable = new class {
            public function __invoke(object $event): string
            {
                return 'invokable';
            }
        };
        $provider = new ListenerProvider()
            ->listen(stdClass::class, static fn(): string => 'closure')
            ->listen(stdClass::class, $invokable)
            ->listen(stdClass::class, $invokable(...))
            ->listen(stdClass::class, 'get_class');

        expect(eventsHeard($provider, new stdClass()))->toBe(['closure', 'invokable', 'invokable', 'stdClass']);
    });

    it('accepts an object method pair', function (): void {
        $listener = new class {
            public function handle(object $event): string
            {
                return 'method';
            }
        };

        expect(eventsHeard(new ListenerProvider()->listen(stdClass::class, [$listener, 'handle']), new stdClass()))
            ->toBe(['method']);
    });

    it('resolves an invokable class from the container on every dispatch', function (): void {
        $container = new Container();
        $mailbox = new Mailbox();
        $container->instance(Mailbox::class, $mailbox);
        SendWelcomeEmail::$instances = 0;
        $provider = new ListenerProvider($container)->listen(UserRegistered::class, SendWelcomeEmail::class);

        expect(SendWelcomeEmail::$instances)->toBe(0); // lazy: nothing is built at registration

        foreach ($provider->getListenersForEvent($event = new UserRegistered('a@b.c')) as $listener) {
            $listener($event);
        }
        foreach ($provider->getListenersForEvent($event) as $listener) {
            $listener($event);
        }

        expect($mailbox->sent)->toBe(['welcome a@b.c', 'welcome a@b.c'])
            ->and(SendWelcomeEmail::$instances)->toBe(2) // autowired fresh, as the container decides
            ->and($event->heardBy)->toBe([SendWelcomeEmail::class, SendWelcomeEmail::class]);
    });

    it('shares a listener the container registered as shared', function (): void {
        $container = new Container();
        $container->set(SendWelcomeEmail::class, static fn(Container $c): SendWelcomeEmail => new SendWelcomeEmail(
            new Mailbox(),
        ));
        $provider = new ListenerProvider($container)->listen(UserRegistered::class, SendWelcomeEmail::class);
        SendWelcomeEmail::$instances = 0;

        eventsHeard($provider, new UserRegistered());
        eventsHeard($provider, new UserRegistered());

        expect(SendWelcomeEmail::$instances)->toBe(1);
    });

    it('resolves a [class, method] listener from the container', function (): void {
        $provider = new ListenerProvider(new Container())->listen(AuditableEvent::class, [AuditTrail::class, 'record']);
        $event = new UserRegistered();

        eventsHeard($provider, $event);

        expect($event->heardBy)->toBe(['audit']);
    });

    it('calls a static [class, method] listener directly, with or without a container', function (
        ?Container $container,
    ): void {
        $provider = new ListenerProvider($container)->listen(UserRegistered::class, [StaticAudit::class, 'record']);
        $event = new UserRegistered();

        eventsHeard($provider, $event);

        expect($event->heardBy)->toBe(['static audit']);
    })->with([
        'with a container' => [new Container()],
        'without a container' => [null],
    ]);

    it('still resolves a non-static [class, method] listener from the container', function (): void {
        $provider = new ListenerProvider(new Container())->listen(UserRegistered::class, [
            StaticAudit::class,
            'instance',
        ]);

        expect(fn(): array => eventsHeard($provider, new UserRegistered()))
            ->toThrow(ContainerException::class, StaticAudit::class);
    });

    it('takes the class of a [class, method] pair as a container id, so it is not checked until dispatch', function (): void {
        $container = new Container();
        $container->set('audit.trail', static fn(): AuditTrail => new AuditTrail());
        $provider = new ListenerProvider($container)->listen(UserRegistered::class, ['audit.trail', 'record']);
        $event = new UserRegistered();

        eventsHeard($provider, $event);

        expect($event->heardBy)->toBe(['audit']);
    });

    it('accepts a [class, method] pair naming an unknown class and fails when it is dispatched', function (): void {
        $provider = new ListenerProvider(new Container())->listen(stdClass::class, ['App\\Nope', 'handle']);

        expect(fn(): array => eventsHeard($provider, new stdClass()))
            ->toThrow(NotFoundException::class, 'App\\Nope');
    });

    it('does not cache the listeners of an anonymous event class', function (): void {
        $provider = new ListenerProvider()->listen(stdClass::class, static fn(): null => null);

        foreach ([new class extends stdClass {}, new class extends stdClass {}] as $event) {
            expect(count([...$provider->getListenersForEvent($event)]))->toBe(1);
        }

        expect((new ReflectionProperty($provider, 'resolved'))->getValue($provider))->toBe([]);
    });

    it('refuses a class without __invoke at listen()', function (): void {
        $provider = new ListenerProvider(new Container());

        expect(fn() => $provider->listen(stdClass::class, NotAListener::class))->toThrow(
            InvalidArgumentException::class,
            NotAListener::class . " is not an invokable class: add a public __invoke(object \$event), or register [" . NotAListener::class . "::class, 'method'].",
        );
    });

    it('fails at dispatch when the resolved listener is not callable', function (string|array $listener, string $message): void {
        $provider = new ListenerProvider(new Container())->listen(stdClass::class, $listener);

        expect(fn(): array => eventsHeard($provider, new stdClass()))->toThrow(LogicException::class, $message);
    })->with([
        'missing method' => [
            [NotAListener::class, 'handle'],
            NotAListener::class . '::handle() is missing or not public; a listener method must be public.',
        ],
        'private method' => [
            [HiddenListener::class, 'record'],
            HiddenListener::class . '::record() is missing or not public; a listener method must be public.',
        ],
        'protected method' => [
            [HiddenListener::class, 'notify'],
            HiddenListener::class . '::notify() is missing or not public; a listener method must be public.',
        ],
    ]);

    it('refuses an unknown event type', function (): void {
        expect(fn(): ListenerProvider => new ListenerProvider()->listen('App\\NoSuchEvent', static fn() => null))
            ->toThrow(
                InvalidArgumentException::class,
                'Unknown event type App\\NoSuchEvent. Pass the name of a class or interface that can be autoloaded, written as Foo::class.',
            );
    });

    it('refuses a class-based listener without a container', function (string|array $listener): void {
        expect(fn(): ListenerProvider => new ListenerProvider()->listen(stdClass::class, $listener))
            ->toThrow(InvalidArgumentException::class, 'A class-based listener needs a container');
    })->with([
        'invokable class' => [SendWelcomeEmail::class],
        '[class, method]' => [[AuditTrail::class, 'record']],
        '[unknown class, method]' => [['App\\Nope', 'handle']],
    ]);

    it('refuses something that is not a listener', function (mixed $listener, string $got): void {
        expect(fn(): ListenerProvider => new ListenerProvider(new Container())->listen(stdClass::class, $listener))
            ->toThrow(
                InvalidArgumentException::class,
                "A listener must be a callable, an invokable class or [class, method]; got {$got}.",
            );
    })->with([
        'a function that does not exist' => ['no_such_function', '"no_such_function" (not a class or a callable)'],
        'a class that does not exist' => ['App\\SendWelcomEmail', '"App\\SendWelcomEmail" (not a class or a callable)'],
        'an empty array' => [[], 'array'],
        'a class without a method' => [[stdClass::class], 'array'],
        'a pair with a third element' => [[stdClass::class, 'handle', 'extra'], 'array'],
        'a pair with a method that is not a string' => [[stdClass::class, 5], 'array'],
        'a keyed pair' => [['class' => stdClass::class, 'method' => 'handle'], 'array'],
        'a pair of numbers' => [[1, 2], 'array'],
        'a pair whose class is an object that is not callable' => [[new stdClass(), 'nope'], 'array'],
        'a pair whose class is not a string' => [[5, 'handle'], 'array'],
    ]);

    it('raises no PHP warning for a malformed pair', function (): void {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            foreach ([[], ['x'], [stdClass::class], ['class' => stdClass::class, 'method' => 'handle']] as $listener) {
                try {
                    new ListenerProvider(new Container())->listen(stdClass::class, $listener);
                } catch (InvalidArgumentException) {
                    // expected
                }
            }
        } finally {
            restore_error_handler();
        }

        expect($warnings)->toBe([]);
    });

    it('sees listeners added after a dispatch', function (): void {
        $provider = new ListenerProvider()->listen(stdClass::class, static fn(): string => 'early');

        expect(eventsHeard($provider, new stdClass()))->toBe(['early']);

        $provider->listen(stdClass::class, static fn(): string => 'late');

        expect(eventsHeard($provider, new stdClass()))->toBe(['early', 'late']);
    });

    it('collects the listeners of an event class once, until the next listen()', function (): void {
        // Seed the cache with a sentinel: a second dispatch returns it only if the cached list is reused, not
        // collected again.
        $sentinel = static fn() => null;
        $provider = new ListenerProvider()->listen(stdClass::class, static fn() => null);

        $provider->getListenersForEvent(new stdClass());
        new ReflectionProperty($provider, 'resolved')->setValue($provider, [stdClass::class => [$sentinel]]);

        expect($provider->getListenersForEvent(new stdClass()))->toBe([$sentinel]);

        $provider->listen(stdClass::class, static fn() => null);

        expect($provider->getListenersForEvent(new stdClass()))->toHaveCount(2)->not->toContain($sentinel);
    });
});
