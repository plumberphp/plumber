<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Responder;
use Plumber\Log\ErrorLogger;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\Router;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\LoggerInterface;

describe('App construction', function (): void {
    it('builds its own container, router and non-debug mode by default', function (): void {
        $app = new App();

        expect($app->container)->toBeInstanceOf(Container::class)
            ->and($app->router)->toBeInstanceOf(Router::class)
            ->and($app->debug)->toBeFalse();
    });

    it('registers itself and its router', function (): void {
        $app = new App();

        expect($app->container->get(App::class))->toBe($app)
            ->and($app->container->get(Router::class))->toBe($app->router)
            ->and($app->container->get(RouterInterface::class))->toBe($app->router);
    });

    it('is freed with its last reference, after serving, without the cycle collector', function (): void {
        $app = new App();
        $app->get('/', static fn(): array => []);
        $app->handle(Requests::make('GET', '/'));
        $weak = WeakReference::create($app);
        $container = WeakReference::create($app->container);
        unset($app);

        expect($weak->get())->toBeNull()->and($container->get())->toBeNull();
    });

    it('is freed after serving a route with middleware, without the cycle collector', function (): void {
        $app = new App();
        $app->get('/', static fn(): array => [])->middleware(
            static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next->handle($request),
        );
        $app->handle(Requests::make('GET', '/'));
        $app->handle(Requests::make('GET', '/'));
        $weak = WeakReference::create($app);
        unset($app);

        expect($weak->get())->toBeNull();
    });

    it('binds the logger and the six PSR-17 factories by default', function (): void {
        $container = new App()->container;

        expect($container->get(LoggerInterface::class))->toBeInstanceOf(ErrorLogger::class);
        $factory = $container->get(RequestFactoryInterface::class);
        expect($factory)->toBeInstanceOf(HttpFactory::class);
        foreach ([
            ResponseFactoryInterface::class,
            ServerRequestFactoryInterface::class,
            StreamFactoryInterface::class,
            UploadedFileFactoryInterface::class,
            UriFactoryInterface::class,
        ] as $id) {
            expect($container->get($id))->toBe($factory);
        }
        expect($container->get(Responder::class))->toBeInstanceOf(Responder::class);
    });

    it('keeps defaults the container already has', function (): void {
        $container = new Container();
        $logger = new RecordingLogger();
        $factory = new HttpFactory();
        $container->instance(LoggerInterface::class, $logger);
        $container->instance(ResponseFactoryInterface::class, $factory);

        new App($container);

        expect($container->get(LoggerInterface::class))->toBe($logger)
            ->and($container->get(ResponseFactoryInterface::class))->toBe($factory)
            ->and($container->get(StreamFactoryInterface::class))->not->toBe($factory);
    });

    it('keeps defaults defined with set() or factory()', function (): void {
        $container = new Container();
        $logger = new RecordingLogger();
        $container->set(LoggerInterface::class, static fn() => $logger);

        new App($container);

        expect($container->get(LoggerInterface::class))->toBe($logger);
    });

    it('lets set() override a default after construction', function (): void {
        $app = new App();
        $logger = new RecordingLogger();

        $app->container->set(LoggerInterface::class, static fn() => $logger);

        expect($app->container->get(LoggerInterface::class))->toBe($logger);
    });

    it('always uses its own router for RouterInterface', function (): void {
        $container = new Container();
        $container->instance(RouterInterface::class, new Router());
        $router = new Router();

        $app = new App($container, router: $router);

        expect($container->get(RouterInterface::class))->toBe($router)
            ->and($app->router)->toBe($router);
    });

    it('serves routes registered on a router passed in', function (): void {
        $router = new Router();
        $router->get('/pre', static fn() => 'pre-registered');
        $app = new App(new Container(), router: $router);
        $app->container->instance(LoggerInterface::class, new RecordingLogger());

        expect((string) $app->handle(Requests::make('GET', '/pre'))->getBody())->toBe('pre-registered');
    });

    it('uses a debug flag from the constructor', function (): void {
        expect(new App(debug: true)->debug)->toBeTrue();
    });

    it('lets handlers use an overridden responder factory', function (): void {
        $container = new Container();
        $container->instance(LoggerInterface::class, new RecordingLogger());
        $calls = 0;
        $container->instance(ResponseFactoryInterface::class, new class($calls) implements ResponseFactoryInterface {
            public function __construct(private int &$calls) {}

            public function createResponse(int $code = 200, string $reasonPhrase = ''): Psr\Http\Message\ResponseInterface
            {
                ++$this->calls;

                return new HttpFactory()->createResponse($code, $reasonPhrase);
            }
        });
        $app = new App($container);
        $app->get('/x', static fn() => ['a' => 1]);

        $app->handle(Requests::make('GET', '/x'));

        expect($calls)->toBeGreaterThan(0);
    });
});
