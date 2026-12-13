<?php

declare(strict_types=1);

use DI\Container;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Factory\AppFactory;

return [
    'build' => static function (Users $users): App {
        AppFactory::setContainer(new Container());
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);

        $json = static function (Response $response, mixed $data, int $status = 200): Response {
            $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));

            return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
        };

        // Not static: Slim binds route closures to its container (a warning on PHP 8.5 for a static one).
        $app->get('/healthz', fn(Request $request, Response $response): Response => $json($response, []));
        $app->get('/api/users', fn(Request $request, Response $response): Response => $json($response, Users::LIST));
        $app->post('/api/users', function (Request $request, Response $response) use ($users, $json): Response {
            $user = $users->save($request->getParsedBody(), 'slim');

            return $user === null ? $json($response, ['error' => 'Not a user.'], 400) : $json($response, $user, 201);
        });

        return $app;
    },
    'run' => static function (App $app): void {
        $app->run();
    },
];
