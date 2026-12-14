<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Runtime\SapiRuntime;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

return [
    'build' => static function (Users $users): App {
        $app = new App();
        $app->middleware(new JsonBodyParser());
        $app->get('/healthz', static fn(): array => []);
        $app->get('/api/users', static fn(): array => Users::LIST);
        $app->post(
            '/api/users',
            static fn(ServerRequestInterface $request, Responder $responder): ResponseInterface => $responder->json(
                $users->save($request->getParsedBody(), 'plumber') ?? throw new HttpException(400, 'Not a user.'),
                201,
            ),
        );

        return $app;
    },
    'run' => static function (App $app): void {
        new SapiRuntime()->run($app);
    },
];
