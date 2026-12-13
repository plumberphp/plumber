<?php

declare(strict_types=1);

use Bench\FlightController;
use Bench\FlightHeader;
use Bench\Items;
use Bench\Greeter;
use Bench\Scenarios;
use DI\Container;
use flight\Engine;

return [
    'name' => 'flight',
    'build' => static function (string $scenario): Engine {
        $app = new Engine();
        $container = new Container();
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
