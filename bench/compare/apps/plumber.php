<?php

declare(strict_types=1);

use Bench\Greeter;
use Bench\Items;
use Bench\PlumberController;
use Bench\Scenarios;
use Bench\Stats;
use Plumber\App;
use Plumber\FrankenPhp\FrankenPhpWorkerRuntime;
use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\Contract\EmitterInterface;
use Plumber\Runtime\SapiEmitter;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

return [
    'name' => 'plumber',
    // Tuned: what Plumber's guides recommend for production, nothing more (see Bench\Tuning). The controller and its
    // dependency are built once per worker instead of autowired on every request (guide/container: "A controller is
    // autowired on every request, unless you set() it"); both are stateless, which is what makes that safe.
    'build' => static function (string $scenario, bool $tuned = false): App {
        $app = new App();

        if ($tuned && ($scenario === 'controller' || $scenario === 'full')) {
            $app->container->share(Greeter::class);
            $app->container->share(PlumberController::class);
        }

        if (Scenarios::middleware($scenario)) {
            foreach (['x-a', 'x-b', 'x-c'] as $header) {
                $app->middleware(
                    static fn(
                        ServerRequestInterface $request,
                        RequestHandlerInterface $next,
                    ): ResponseInterface => $next->handle($request)->withHeader($header, '1'),
                );
            }
        }

        if (Scenarios::jsonBody($scenario)) {
            $app->middleware(new JsonBodyParser());
        }

        switch ($scenario) {
            case 'empty':
                break;
            case 'hello':
            case 'middleware':
                $app->get('/hello', static fn(): array => ['message' => 'Hello, world!']);
                break;
            case 'param':
                $app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);
                break;
            case 'routes20':
            case 'miss20':
                for ($i = 0; $i < 20; $i++) {
                    $app->get("/static/{$i}", static fn(): array => ['i' => $i]);
                }
                break;
            case 'routes200':
                for ($i = 0; $i < 200; $i++) {
                    $app->get("/static/{$i}", static fn(): array => ['i' => $i]);
                }
                break;
            case 'controller':
                $app->get('/users/{id:\d+}', [PlumberController::class, 'show']);
                break;
            case 'json':
                $app->map([Method::Post, Method::Put, Method::Patch, Method::Delete], '/echo', static fn(ServerRequestInterface $request): array => $request->getParsedBody());
                break;
            case 'list':
                $app->get('/items/{n:\d+}', static fn(int $n): array => ['items' => Items::make($n)]);
                break;
            case 'slow':
                $app->get('/slow', static function (): array {
                    usleep(5_000);

                    return ['message' => 'Hello, world!'];
                });
                break;
            case 'security':
                $app->get('/hello', static fn(): array => ['message' => 'Hello, world!']);
                $app->map([Method::Post, Method::Put, Method::Patch, Method::Delete], '/echo', static fn(ServerRequestInterface $request): array => ['body' => $request->getParsedBody()]);
                $app->get('/boom', static fn(): never => throw new RuntimeException('Cannot reach db.internal:5432 as app with password hunter2.'));
                $app->delete('/item', static fn(): array => ['deleted' => true]);
                break;
            case 'full':
                $app->post('/users', [PlumberController::class, 'create']);
                break;
        }

        return $app;
    },
    // A runtime belongs to its app, as in production: FrankenPhpWorkerRuntime is built once at worker boot and then
    // serves every request, and a classic script builds one per process (so per request). The first run() for an
    // app builds it; the worker loop calls run() again with the same app and reuses it.
    'run' => static function (App $app): void {
        static $runtimes = new WeakMap();

        ($runtimes[$app] ??= new SapiRuntime())->run($app);
    },
    // Tuned worker: the documented worker runtime (guide/runtimes) owns the request loop, so worker.php hands it the
    // app instead of looping itself. It is the same per-request work (request from globals, app, emitter, last-resort
    // wrapper) plus a gc_collect_cycles() after each request.
    'loop' => static function (App $app): void {
        // The runtime owns the loop, so the per-request timing of src/Stats.php is hung on its two public seams: the
        // handler (it answers /__bench_stats before the app) and the emitter (the end of the request).
        $handler = new class($app) implements RequestHandlerInterface {
            public function __construct(private readonly App $app) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if (!Stats::requested()) {
                    return $this->app->handle($request);
                }

                $http = new HttpFactory();

                return $http->createResponse()
                    ->withHeader('content-type', 'application/json')
                    ->withBody($http->createStream(Stats::snapshot()));
            }
        };
        $emitter = new class(new SapiEmitter()) implements EmitterInterface {
            public function __construct(private readonly EmitterInterface $inner) {}

            public function emit(ResponseInterface $response): void
            {
                $this->inner->emit($response);
                Stats::requested() || Stats::record();
            }
        };

        new FrankenPhpWorkerRuntime(emitter: $emitter)->run($handler);
    },
];
