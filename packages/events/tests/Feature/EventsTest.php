<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Events\EventDispatcher;
use Plumber\Events\Events;
use Plumber\Events\ListenerProvider;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Events\Tests\Support\Fixture\Event\AuditTrail;
use Plumber\Events\Tests\Support\Fixture\Event\Mailbox;
use Plumber\Events\Tests\Support\Fixture\Event\SendWelcomeEmail;
use Plumber\Events\Tests\Support\Fixture\Event\UserEvent;
use Plumber\Events\Tests\Support\Fixture\Event\UserRegistered;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

describe('Events extension', function (): void {
    it('binds a PSR-14 dispatcher and provider, shared', function (): void {
        $app = new App()->extend(new Events());

        expect($app->container->get(EventDispatcherInterface::class))->toBeInstanceOf(EventDispatcher::class)
            ->and($app->container->get(EventDispatcherInterface::class))
            ->toBe($app->container->get(EventDispatcherInterface::class))
            ->and($app->container->get(ListenerProviderInterface::class))->toBeInstanceOf(ListenerProvider::class);
    });

    it('lets a handler dispatch through an autowired dispatcher to listeners registered on the extension', function (): void {
        $app = new App()->extend($events = new Events());
        $mailbox = new Mailbox();
        $app->container->instance(Mailbox::class, $mailbox);
        $events->listen(UserRegistered::class, SendWelcomeEmail::class)
            ->listen(UserEvent::class, [AuditTrail::class, 'record'])
            ->listen(UserRegistered::class, static function (UserRegistered $event): void {
                $event->heardBy[] = 'closure';
            });
        $app->post(
            '/users',
            static fn(EventDispatcherInterface $events): array => $events->dispatch(new UserRegistered('ada@x.io'))->heardBy,
        );

        $response = $app->handle(new HttpFactory()->createServerRequest('POST', '/users'));

        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode((string) $response->getBody(), true))
            ->toBe([SendWelcomeEmail::class, 'audit', 'closure'])
            ->and($mailbox->sent)->toBe(['welcome ada@x.io']);
    });

    it('answers a listener failure like any handler failure: a logged 500', function (): void {
        $app = new App()->extend($events = new Events());
        $events->listen(UserRegistered::class, static fn() => throw new RuntimeException('boom'));
        $app->get('/x', static fn(EventDispatcherInterface $events): object => $events->dispatch(new UserRegistered()));
        $logged = [];
        $app->container->instance(Psr\Log\LoggerInterface::class, new class($logged) extends Psr\Log\AbstractLogger {
            public function __construct(
                private array &$logged,
            ) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logged[] = $context['message'] ?? $message;
            }
        });

        $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/x'));

        expect($response->getStatusCode())->toBe(500)
            ->and($logged)->toBe(['boom']);
    });

    it('keeps a dispatcher or provider registered before the extension', function (): void {
        $container = new Container();
        $provider = new ListenerProvider($container);
        $container->instance(ListenerProviderInterface::class, $provider);
        new App($container)->extend($events = new Events());
        $events->listen(stdClass::class, static function (stdClass $e): void {
            $e->heard = true;
        });

        $event = $container->get(EventDispatcherInterface::class)->dispatch(new stdClass());

        expect($container->get(ListenerProviderInterface::class))->toBe($provider)
            ->and($event->heard ?? false)->toBeTrue();

        $custom = new EventDispatcher(new ListenerProvider());
        $other = new Container();
        $other->instance(EventDispatcherInterface::class, $custom);

        expect(new App($other)->extend(new Events())->container->get(EventDispatcherInterface::class))->toBe($custom);
    });

    it('refuses listen() when ListenerProviderInterface is bound to a provider of another kind', function (): void {
        $container = new Container();
        $container->instance(ListenerProviderInterface::class, new class implements ListenerProviderInterface {
            public function getListenersForEvent(object $event): iterable
            {
                return [];
            }
        });

        $events = new Events();
        new App($container)->extend($events);

        expect(fn(): Events => $events->listen(stdClass::class, static fn() => null))
            ->toThrow(LogicException::class, 'bound to another provider');
    });

    it('lets the provider\'s refusal of an unknown event type or a bad listener out of listen()', function (
        string $event,
        mixed $listener,
        string $message,
    ): void {
        $events = new Events();
        new App()->extend($events);

        expect(fn(): Events => $events->listen($event, $listener))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'an unknown event type' => ['App\\NoSuchEvent', static fn() => null, 'Unknown event type App\\NoSuchEvent'],
        'something that is not a listener' => [stdClass::class, 'no_such_function', 'A listener must be a callable'],
    ]);

    it('keeps listeners given before register(), so one expression sets the extension up', function (): void {
        $app = new App()->extend(new Events()->listen(UserRegistered::class, SendWelcomeEmail::class)
            ->listen(UserEvent::class, [AuditTrail::class, 'record']));
        $app->container->instance(Mailbox::class, $mailbox = new Mailbox());

        $event = $app->container->get(EventDispatcherInterface::class)->dispatch(new UserRegistered('ada@x.io'));

        expect($event->heardBy)->toBe([SendWelcomeEmail::class, 'audit'])
            ->and($mailbox->sent)->toBe(['welcome ada@x.io']);
    });

    it('refuses a bad listener given before register() at register(), when the app boots', function (): void {
        $events = new Events()->listen('App\\NoSuchEvent', static fn() => null);

        expect(fn(): App => new App()->extend($events))
            ->toThrow(InvalidArgumentException::class, 'Unknown event type App\\NoSuchEvent');
    });

    it('refuses listeners given before register() when the provider bound first is of another kind', function (): void {
        $container = new Container();
        $container->instance(ListenerProviderInterface::class, new class implements ListenerProviderInterface {
            public function getListenersForEvent(object $event): iterable
            {
                return [];
            }
        });
        $events = new Events()->listen(stdClass::class, static fn() => null);

        expect(fn(): App => new App($container)->extend($events))
            ->toThrow(LogicException::class, 'bound to another provider');
    });

    it('binds lazily: nothing is built until something asks for it', function (): void {
        $app = new App()->extend(new Events());
        $built = new ReflectionProperty(Container::class, 'instances')->getValue($app->container);

        expect($built)->not->toHaveKey(ListenerProviderInterface::class)
            ->and($built)->not->toHaveKey(EventDispatcherInterface::class)
            ->and($app->container->has(EventDispatcherInterface::class))->toBeTrue();
    });

    it('leaves an app without the extension free of event bindings', function (): void {
        expect(new App()->container->has(EventDispatcherInterface::class))->toBeFalse();
    });
});
