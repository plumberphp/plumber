<?php

declare(strict_types=1);

use Bench\Items;
use Bench\Scenarios;
use Bench\SlimController;
use DI\Container;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\App;
use Slim\Factory\AppFactory;

return [
    'name' => 'slim',
    'build' => static function (string $scenario): App {
        AppFactory::setContainer(new Container());
        $app = AppFactory::create();

        // Closures are not static: Slim binds them to its container, and a static one is a warning on PHP 8.5.
        // Added last runs first: error → routing → body parsing → user middleware → handler. Slim needs the
        // first two to answer a 404 at all (plumber adds its own); body parsing is Slim's JsonBodyParser.
        if (Scenarios::middleware($scenario)) {
            foreach (['x-a', 'x-b', 'x-c'] as $header) {
                $app->add(
                    fn(Request $request, Handler $next): Response => $next->handle($request)->withHeader($header, '1'),
                );
            }
        }

        if (Scenarios::jsonBody($scenario)) {
            $app->addBodyParsingMiddleware();
        }

        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);

        $json = fn(Response $response, array $data): Response => SlimController::json($response, $data);

        switch ($scenario) {
            case 'empty':
                break;
            case 'hello':
            case 'middleware':
                $app->get('/hello', fn(Request $request, Response $response): Response => $json($response, [
                    'message' => 'Hello, world!',
                ]));
                break;
            case 'param':
                $app->get('/users/{id:\d+}', fn(
                    Request $request,
                    Response $response,
                    array $args,
                ): Response => $json($response, ['id' => (int) $args['id']]));
                break;
            case 'routes20':
            case 'miss20':
                for ($i = 0; $i < 20; $i++) {
                    $app->get("/static/{$i}", fn(Request $request, Response $response): Response => $json($response, [
                        'i' => $i,
                    ]));
                }
                break;
            case 'routes200':
                for ($i = 0; $i < 200; $i++) {
                    $app->get("/static/{$i}", fn(Request $request, Response $response): Response => $json($response, [
                        'i' => $i,
                    ]));
                }
                break;
            case 'controller':
                $app->get('/users/{id:\d+}', [SlimController::class, 'show']);
                break;
            case 'json':
                $app->map(['POST', 'PUT', 'PATCH', 'DELETE'], '/echo', fn(Request $request, Response $response): Response => $json(
                    $response,
                    $request->getParsedBody(),
                ));
                break;
            case 'list':
                $app->get('/items/{n:\d+}', fn(Request $request, Response $response, array $args): Response => $json(
                    $response,
                    ['items' => Items::make((int) $args['n'])],
                ));
                break;
            case 'slow':
                $app->get('/slow', function (Request $request, Response $response) use ($json): Response {
                    usleep(5_000);

                    return $json($response, ['message' => 'Hello, world!']);
                });
                break;
            case 'security':
                $app->get('/hello', fn(Request $request, Response $response): Response => $json($response, ['message' => 'Hello, world!']));
                $app->map(['POST', 'PUT', 'PATCH', 'DELETE'], '/echo', fn(Request $request, Response $response): Response => $json($response, ['body' => $request->getParsedBody()]));
                $app->get('/boom', fn(): never => throw new RuntimeException('Cannot reach db.internal:5432 as app with password hunter2.'));
                $app->delete('/item', fn(Request $request, Response $response): Response => $json($response, ['deleted' => true]));
                break;
            case 'full':
                $app->post('/users', [SlimController::class, 'create']);
                break;
        }

        return $app;
    },
    'run' => static function (App $app): void {
        $app->run();
    },
];
