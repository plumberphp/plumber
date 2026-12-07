<?php

declare(strict_types=1);

use NandorDudas\Plumber\App;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Event\EventDispatcher;
use NandorDudas\Plumber\Event\ListenerProvider;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\AuditTrail;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\Mailbox;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\SendWelcomeEmail;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserEvent;
use NandorDudas\Plumber\Tests\Support\Fixture\Event\UserRegistered;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

describe('App events', function (): void {
    it('binds a PSR-14 dispatcher and provider by default, shared', function (): void {
        $app = new App();

        expect($app->container->get(EventDispatcherInterface::class))->toBeInstanceOf(EventDispatcher::class)
            ->and($app->container->get(EventDispatcherInterface::class))
            ->toBe($app->container->get(EventDispatcherInterface::class))
            ->and($app->container->get(ListenerProviderInterface::class))->toBeInstanceOf(ListenerProvider::class);
    });

    it('lets a handler dispatch through an autowired dispatcher to listeners registered on the app', function (): void {
        $app = new App();
        $mailbox = new Mailbox();
        $app->container->instance(Mailbox::class, $mailbox);
        $app->listen(UserRegistered::class, SendWelcomeEmail::class)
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
        $app = new App();
        $app->listen(UserRegistered::class, static fn() => throw new RuntimeException('boom'));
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

    it('keeps a dispatcher or provider registered before the app', function (): void {
        $container = new Container();
        $provider = new ListenerProvider($container);
        $container->instance(ListenerProviderInterface::class, $provider);
        $app = new App($container);
        $app->listen(stdClass::class, static function (stdClass $e): void {
            $e->heard = true;
        });

        $event = $container->get(EventDispatcherInterface::class)->dispatch(new stdClass());

        expect($container->get(ListenerProviderInterface::class))->toBe($provider)
            ->and($event->heard ?? false)->toBeTrue();

        $custom = new EventDispatcher(new ListenerProvider());
        $other = new Container();
        $other->instance(EventDispatcherInterface::class, $custom);

        expect(new App($other)->container->get(EventDispatcherInterface::class))->toBe($custom);
    });

    it('refuses listen() when ListenerProviderInterface is bound to a provider of another kind', function (): void {
        $container = new Container();
        $container->instance(ListenerProviderInterface::class, new class implements ListenerProviderInterface {
            public function getListenersForEvent(object $event): iterable
            {
                return [];
            }
        });

        expect(fn(): App => new App($container)->listen(stdClass::class, static fn() => null))
            ->toThrow(LogicException::class, 'bound to another provider');
    });
});
