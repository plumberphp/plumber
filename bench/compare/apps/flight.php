<?php

declare(strict_types=1);

use Bench\FlightController;
use Bench\FlightHeader;
use Bench\Items;
use Bench\Greeter;
use Bench\Scenarios;
use DI\Container;
use DI\ContainerBuilder;
use flight\Engine;

use function DI\autowire;

return [
    'name' => 'flight',
    'build' => static function (string $scenario, bool $tuned = false): Engine {
        $app = new Engine();
        if ($tuned) {
            // Flight's recommended production configuration, https://docs.flightphp.com/en/v3/learn/security (the first
            // four) and https://docs.flightphp.com/en/v3/learn/configuration (case_sensitive: skips the
            // case-insensitive regex flag and strtolower() of the router, and matches the other two frameworks).
            $app->set('flight.debug', false);
            $app->set('flight.allow_method_override', false);
            $app->set('flight.log_errors', true);
            $app->set('flight.views.restrict_to_path', true);
            $app->set('flight.case_sensitive', true);
            // https://php-di.org/doc/performances.html, as for Slim.
            $builder = new ContainerBuilder();
            $builder->enableCompilation('/tmp/bench-di-flight');
            $builder->writeProxiesToFile(true, '/tmp/bench-di-flight/proxies');
            $builder->addDefinitions([FlightController::class => autowire(), Greeter::class => autowire()]);
            $container = $builder->build();
        } else {
            $container = new Container();
        }

        $container->set(Engine::class, $app);
        $app->registerContainerHandler($container);

        $middleware = Scenarios::middleware($scenario)
            ? [new FlightHeader($app, 'x-a'), new FlightHeader($app, 'x-b'), new FlightHeader($app, 'x-c')]
            : [];
        $route = static function (string $pattern, mixed $handler) use ($app, $middleware): void {
            $r = $app->route($pattern, $handler);
            if ($middleware !== []) {
                $r->addMiddleware($middleware);
            }
        };

        switch ($scenario) {
            case 'empty':
                break;
            case 'hello':
            case 'middleware':
                $route('GET /hello', static fn() => $app->json(['message' => 'Hello, world!']));
                break;
            case 'param':
                $route('GET /users/@id:[0-9]+', static fn(string $id) => $app->json(['id' => (int) $id]));
                break;
            case 'routes20':
            case 'miss20':
                for ($i = 0; $i < 20; $i++) {
                    $route("GET /static/{$i}", static fn() => $app->json(['i' => $i]));
                }
                break;
            case 'routes200':
                for ($i = 0; $i < 200; $i++) {
                    $route("GET /static/{$i}", static fn() => $app->json(['i' => $i]));
                }
                break;
            case 'controller':
                $route('GET /users/@id:[0-9]+', [FlightController::class, 'show']);
                break;
            case 'json':
                $route('POST|PUT|PATCH|DELETE /echo', static fn() => $app->json($app->request()->data->getData()));
                break;
            case 'list':
                $route('GET /items/@n:[0-9]+', static fn(string $n) => $app->json(['items' => Items::make((int) $n)]));
                break;
            case 'slow':
                $route('GET /slow', static function () use ($app): void {
                    usleep(5_000);
                    $app->json(['message' => 'Hello, world!']);
                });
                break;
            case 'security':
                $route('GET /hello', static fn() => $app->json(['message' => 'Hello, world!']));
                $route('POST|PUT|PATCH|DELETE /echo', static fn() => $app->json(['body' => $app->request()->data->getData()]));
                $route('GET /boom', static fn(): never => throw new RuntimeException('Cannot reach db.internal:5432 as app with password hunter2.'));
                $route('DELETE /item', static fn() => $app->json(['deleted' => true]));
                break;
            case 'full':
                $route('POST /users', [FlightController::class, 'create']);
                break;
        }

        return $app;
    },
    'run' => static function (Engine $app): void {
        $app->start();
    },
];
