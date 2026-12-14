<?php

declare(strict_types=1);

namespace Plumber;

use Closure;
use Override;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Stream;
use Plumber\Http\Responder;
use Plumber\Log\ErrorLogger;
use Plumber\Log\PhpErrors;
use Plumber\Middleware\ErrorMiddleware;
use Plumber\Middleware\Pipeline;
use Plumber\Middleware\RouteHandler;
use Plumber\Middleware\RoutingMiddleware;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\HandlerInvoker;
use Plumber\Routing\Route;
use Plumber\Routing\Router;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use WeakReference;

/**
 * The application: a PSR-15 handler running outer middleware → error handling → global middleware → routing →
 * route middleware → route handler. The entry script picks the runtime that feeds it requests (see Runtime\*).
 *
 * The constructor binds RouterInterface to its router, and registers defaults unless the id is already registered:
 * LoggerInterface (ErrorLogger) and the six PSR-17 factory interfaces (one shared HttpFactory). Responder is autowired
 * from those, so override any of them with `$container->set()` before the first request. Packages add theirs
 * through extend().
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type MiddlewareSpec from Route
 */
final class App implements RequestHandlerInterface
{
    /** @var list<MiddlewareSpec> */
    private array $outerMiddleware = [];

    /** @var list<MiddlewareSpec> */
    private array $middleware = [];

    private ?Pipeline $pipeline = null;

    public function __construct(
        public readonly Container $container = new Container(),
        public readonly bool $debug = false,
        public readonly Router $router = new Router(),
    ) {
        // Weakly: the container holding the app that holds it would be a cycle, freed only by the cycle collector.
        $app = WeakReference::create($this);
        $container->factory(self::class, static fn(): ?self => $app->get());
        $container->instance(Router::class, $router);
        // Always this router: routes are registered on it, so matching through another one would miss them.
        $container->instance(RouterInterface::class, $router);

        $factory = new HttpFactory();
        foreach ([
            LoggerInterface::class => new ErrorLogger(),
            RequestFactoryInterface::class => $factory,
            ResponseFactoryInterface::class => $factory,
            ServerRequestFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
            UploadedFileFactoryInterface::class => $factory,
            UriFactoryInterface::class => $factory,
        ] as $id => $default) {
            if ($container->has($id)) {
                continue;
            }

            $container->instance($id, $default);
        }
    }

    /**
     * Plugs packages in: each registers its services (and middleware or routes) on this app, in order. Call it at
     * boot, before the first request.
     */
    public function extend(ExtensionInterface ...$extensions): static
    {
        foreach ($extensions as $extension) {
            $extension->register($this);
        }

        return $this;
    }

    /**
     * Sends what PHP reports outside the exception system to the app's logger (see PhpErrors): a warning or notice
     * becomes a logged 500, a deprecation a log line, an uncaught exception or fatal error a critical one. The
     * handlers are process-global: call it once at boot, after binding the logger, never per request.
     */
    public function handlePhpErrors(): static
    {
        new PhpErrors($this->container->make(LoggerInterface::class))->register();

        return $this;
    }

    /**
     * ErrorMiddleware turns every failure inside the pipeline into a response; this throws only when the pipeline
     * itself can't be built (a misconfigured container) or an outer middleware fails, which the runtimes answer
     * with a bare 500.
     *
     * A HEAD request is routed like a GET, and its response loses the body (RFC 9110 §9.3.2) but keeps the size
     * the GET would have sent.
     */
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = ($this->pipeline ??= $this->pipeline())->handle($request);
        if ($request->getMethod() !== Method::Head->value) {
            return $response;
        }

        $size = $response->getBody()->getSize();
        if ($size !== null && $size > 0 && !$response->hasHeader('Content-Length')) {
            $response = $response->withHeader('Content-Length', (string) $size);
        }

        return $response->withBody(Stream::fromString());
    }

    /**
     * @param MiddlewareSpec ...$middleware runs around every request, in the given order
     */
    public function middleware(MiddlewareInterface|Closure|string ...$middleware): static
    {
        $this->middleware = [...$this->middleware, ...array_values($middleware)];
        $this->pipeline = null;

        return $this;
    }

    /**
     * Middleware outside error handling: it sees every response, error responses included, so headers it adds
     * (CORS, a request id) reach a 404 or a 500 too. It must not throw: nothing outside it turns an exception into
     * a response, so the runtime answers with a bare 500.
     *
     * @param MiddlewareSpec ...$middleware runs around error handling, in the given order
     */
    public function outerMiddleware(MiddlewareInterface|Closure|string ...$middleware): static
    {
        $this->outerMiddleware = [...$this->outerMiddleware, ...array_values($middleware)];
        $this->pipeline = null;

        return $this;
    }

    /**
     * @param Method|non-empty-list<Method> $methods
     * @param Handler $handler
     */
    public function map(Method|array $methods, string $path, Closure|array|string $handler): Route
    {
        return $this->router->map($methods, $path, $handler);
    }

    /** @param Handler $handler */
    public function get(string $path, Closure|array|string $handler): Route
    {
        return $this->router->get($path, $handler);
    }

    /** @param Handler $handler */
    public function post(string $path, Closure|array|string $handler): Route
    {
        return $this->router->post($path, $handler);
    }

    /** @param Handler $handler */
    public function put(string $path, Closure|array|string $handler): Route
    {
        return $this->router->put($path, $handler);
    }

    /** @param Handler $handler */
    public function patch(string $path, Closure|array|string $handler): Route
    {
        return $this->router->patch($path, $handler);
    }

    /** @param Handler $handler */
    public function delete(string $path, Closure|array|string $handler): Route
    {
        return $this->router->delete($path, $handler);
    }

    /** @param Handler $handler */
    public function any(string $path, Closure|array|string $handler): Route
    {
        return $this->router->any($path, $handler);
    }

    /**
     * @param Closure(Router): void $routes
     * @param list<MiddlewareSpec> $middleware
     */
    public function group(string $prefix, Closure $routes, array $middleware = []): void
    {
        $this->router->group($prefix, $routes, $middleware);
    }

    /**
     * Registers the #[Route] methods of the given controllers.
     *
     * @param class-string ...$controllers
     */
    public function controllers(string ...$controllers): void
    {
        $this->router->controllers(...$controllers);
    }

    private function pipeline(): Pipeline
    {
        $container = $this->container;
        $routeHandler = new RouteHandler(
            $container,
            new HandlerInvoker($container, $container->make(Responder::class)),
        );

        return Pipeline::of(
            $container,
            [
                ...$this->outerMiddleware,
                new ErrorMiddleware(
                    $container->make(Responder::class),
                    $container->make(LoggerInterface::class),
                    $this->debug,
                ),
                ...$this->middleware,
                new RoutingMiddleware($this->router),
            ],
            $routeHandler->handle(...),
        );
    }
}
