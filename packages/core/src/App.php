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
use Plumber\Log\Internal\PhpErrors;
use Plumber\Middleware\Internal\ErrorMiddleware;
use Plumber\Middleware\Internal\Pipeline;
use Plumber\Middleware\Internal\RouteHandler;
use Plumber\Middleware\Internal\RoutingMiddleware;
use Plumber\Routing\Contract\RouterInterface;
use Plumber\Routing\Internal\HandlerInvoker;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\Router;
use Plumber\Runtime\Contract\RuntimeInterface;
use Plumber\Runtime\SapiRuntime;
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
 * route middleware → route handler. The entry script serves it with run(), which takes the runtime that feeds it
 * requests (see Runtime\*).
 *
 * The constructor binds RouterInterface to its router, and registers defaults unless the id is already registered:
 * LoggerInterface (ErrorLogger) and the six PSR-17 factory interfaces (one shared HttpFactory). Responder is autowired
 * from those, so override any of them with `$container->set()` before the first request. Packages add theirs
 * through extend().
 *
 * @phpstan-import-type Handler from RouteDefinition
 * @phpstan-import-type MiddlewareSpec from RouteDefinition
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

        // Instances, not fallback() factories: built here anyway (one HttpFactory serves the six PSR-17 ids) and used
        // by every request, and in classic mode every request builds the app.
        $http = new HttpFactory();
        $container->fallbackInstances([
            LoggerInterface::class => new ErrorLogger(),
            RequestFactoryInterface::class => $http,
            ResponseFactoryInterface::class => $http,
            ServerRequestFactoryInterface::class => $http,
            StreamFactoryInterface::class => $http,
            UploadedFileFactoryInterface::class => $http,
            UriFactoryInterface::class => $http,
        ]);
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
     * Serves requests, the one call an entry script makes: `(require dirname(__DIR__) . '/bootstrap.php')->run();`
     * in classic mode, `->run(new FrankenPhpWorkerRuntime())` in a FrankenPHP worker.
     *
     * Before the first request it sends what PHP reports outside the exception system to the app's logger (a
     * warning or notice becomes a logged 500, a deprecation a log line, an uncaught exception or a fatal error a
     * critical one and a bare 500), then builds the pipeline and checks the route table, so a misconfigured container
     * or a duplicate route fails here, at boot. The runtime logs what escapes the app through the same logger.
     *
     * PHP's error handlers are process-global: call it once, at the end of the entry script. To serve without
     * them, call the runtime yourself: `new SapiRuntime()->run($app)`.
     */
    public function run(RuntimeInterface $runtime = new SapiRuntime()): void
    {
        $logger = $this->container->make(LoggerInterface::class);
        new PhpErrors($logger)->register();
        $this->pipeline ??= $this->pipeline();
        $runtime->run($this, $logger);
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
    public function map(Method|array $methods, string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->map($methods, $path, $handler);
    }

    /** @param Handler $handler */
    public function get(string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->get($path, $handler);
    }

    /** @param Handler $handler */
    public function post(string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->post($path, $handler);
    }

    /** @param Handler $handler */
    public function put(string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->put($path, $handler);
    }

    /** @param Handler $handler */
    public function patch(string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->patch($path, $handler);
    }

    /** @param Handler $handler */
    public function delete(string $path, Closure|array|string $handler): RouteDefinition
    {
        return $this->router->delete($path, $handler);
    }

    /** @param Handler $handler */
    public function any(string $path, Closure|array|string $handler): RouteDefinition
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
        $this->router->compile();
        $container = $this->container;
        $responder = $container->make(Responder::class);
        $routeHandler = new RouteHandler($container, new HandlerInvoker($container, $responder));

        return Pipeline::of(
            $container,
            [
                ...$this->outerMiddleware,
                new ErrorMiddleware($responder, $container->make(LoggerInterface::class), $this->debug),
                ...$this->middleware,
                new RoutingMiddleware($this->router),
            ],
            $routeHandler->handle(...),
        );
    }
}
