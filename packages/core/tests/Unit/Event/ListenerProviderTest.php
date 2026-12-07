<?php

declare(strict_types=1);

use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Event\ListenerProvider;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\AuditableEvent;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\AuditTrail;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\Mailbox;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\NotAListener;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\SendWelcomeEmail;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserDeleted;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserEvent;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserRegistered;

/**
 * @return list<string> what each listener of $event reports when called
 */
function plumberHeard(ListenerProvider $provider, object $event): array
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

        expect(plumberHeard($provider, new UserRegistered()))->toBe(['first', 'second']);
    });

    it('lets a listener of a parent class or an interface hear the event, keeping registration order', function (): void {
        $provider = new ListenerProvider()
            ->listen(AuditableEvent::class, static fn(): string => 'interface')
            ->listen(UserRegistered::class, static fn(): string => 'class')
            ->listen(UserEvent::class, static fn(): string => 'parent');

        expect(plumberHeard($provider, new UserRegistered()))->toBe(['interface', 'class', 'parent'])
            ->and(plumberHeard($provider, new UserDeleted()))->toBe(['parent'])
            ->and(plumberHeard($provider, new stdClass()))->toBe([]);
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

        expect(plumberHeard($provider, new stdClass()))->toBe(['closure', 'invokable', 'invokable', 'stdClass']);
    });

    it('accepts an object method pair', function (): void {
        $listener = new class {
            public function handle(object $event): string
            {
                return 'method';
            }
        };

        expect(plumberHeard(new ListenerProvider()->listen(stdClass::class, [$listener, 'handle']), new stdClass()))
            ->toBe(['method']);
    });

    it('resolves an invokable class from the container on every dispatch', function (): void {
        $container = new Container();
        $mailbox = new Mailbox();
        $container->instance(Mailbox::class, $mailbox);
        $provider = new ListenerProvider($container)->listen(UserRegistered::class, SendWelcomeEmail::class);
        SendWelcomeEmail::$instances = 0;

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

        plumberHeard($provider, new UserRegistered());
        plumberHeard($provider, new UserRegistered());

        expect(SendWelcomeEmail::$instances)->toBe(1);
    });

    it('resolves a [class, method] listener from the container', function (): void {
        $provider = new ListenerProvider(new Container())->listen(AuditableEvent::class, [AuditTrail::class, 'record']);
        $event = new UserRegistered();

        plumberHeard($provider, $event);

        expect($event->heardBy)->toBe(['audit']);
    });

    it('fails at dispatch when the resolved listener is not callable', function (string|array $listener, string $message): void {
        $provider = new ListenerProvider(new Container())->listen(stdClass::class, $listener);

        expect(fn(): array => plumberHeard($provider, new stdClass()))->toThrow(LogicException::class, $message);
    })->with([
        'not invokable' => [NotAListener::class, NotAListener::class . ' has no listener method __invoke.'],
        'missing method' => [[NotAListener::class, 'handle'], NotAListener::class . ' has no listener method handle.'],
    ]);

    it('refuses an unknown event type', function (): void {
        expect(fn(): ListenerProvider => new ListenerProvider()->listen('App\\NoSuchEvent', static fn() => null))
            ->toThrow(InvalidArgumentException::class, 'Unknown event type App\\NoSuchEvent.');
    });

    it('refuses a class-based listener without a container', function (string|array $listener): void {
        expect(fn(): ListenerProvider => new ListenerProvider()->listen(stdClass::class, $listener))
            ->toThrow(InvalidArgumentException::class, 'A class-based listener needs a container');
    })->with([
        'invokable class' => [SendWelcomeEmail::class],
        '[class, method]' => [[AuditTrail::class, 'record']],
    ]);

    it('refuses something that is not a listener', function (): void {
        expect(fn(): ListenerProvider => new ListenerProvider()->listen(stdClass::class, 'no_such_function'))
            ->toThrow(InvalidArgumentException::class, 'A listener must be a callable');
    });

    it('sees listeners added after a dispatch', function (): void {
        $provider = new ListenerProvider()->listen(stdClass::class, static fn(): string => 'early');

        expect(plumberHeard($provider, new stdClass()))->toBe(['early']);

        $provider->listen(stdClass::class, static fn(): string => 'late');

        expect(plumberHeard($provider, new stdClass()))->toBe(['early', 'late']);
    });

    it('returns the same list for repeated dispatches of a class', function (): void {
        $provider = new ListenerProvider()->listen(stdClass::class, static fn() => null);

        expect($provider->getListenersForEvent(new stdClass()))->toBe($provider->getListenersForEvent(new stdClass()));
    });
});
