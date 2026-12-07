<?php

declare(strict_types=1);

namespace NandorDudas\Plumber;

use Closure;
use NandorDudas\Plumber\Container\Container;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use NandorDudas\Plumber\Http\Message\Stream;
use NandorDudas\Plumber\Http\Responder;
use NandorDudas\Plumber\Log\ErrorLogger;
use NandorDudas\Plumber\Middleware\ErrorMiddleware;
use NandorDudas\Plumber\Middleware\Pipeline;
use NandorDudas\Plumber\Middleware\RouteHandler;
use NandorDudas\Plumber\Middleware\RoutingMiddleware;
use NandorDudas\Plumber\Routing\Contract\RouterInterface;
use NandorDudas\Plumber\Routing\HandlerInvoker;
use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\Router;
use Override;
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

/**
 * The application: a PSR-15 handler running error handling → global middleware → routing → route middleware →
 * route handler. The entry script picks the runtime that feeds it requests (see Runtime\*).
 *
 * The constructor binds RouterInterface to its router, and registers defaults unless the id is already registered:
 * LoggerInterface (ErrorLogger) and the six PSR-17 factory interfaces (one shared HttpFactory). Responder is
 * autowired from those, so override any of them with `$container->set()` before the first request.
 *
 * @phpstan-import-type Handler from Route
 * @phpstan-import-type MiddlewareSpec from Route
 */
final class App implements RequestHandlerInterface
{
    /** @var list<MiddlewareSpec> */
    private array $middleware = [];

    private ?Pipeline $pipeline = null;

    public function __construct(
        public readonly Container $container = new Container(),
        public readonly bool $debug = false,
        public readonly Router $router = new Router(),
    ) {
        $container->instance(self::class, $this);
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
     * ErrorMiddleware turns every failure inside the pipeline into a response; this throws only when the pipeline
     * itself can't be built (a misconfigured container), which the runtimes answer with a bare 500.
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
