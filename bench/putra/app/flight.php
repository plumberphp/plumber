<?php

declare(strict_types=1);

use flight\Engine;

return [
    'build' => static function (Users $users): Engine {
        $app = new Engine();
        $app->route('GET /healthz', static fn() => $app->json([]));
        $app->route('GET /api/users', static fn() => $app->json(Users::LIST));
        $app->route('POST /api/users', static function () use ($app, $users): void {
            $user = $users->save($app->request()->data->getData(), 'flight');
            $user === null ? $app->json(['error' => 'Not a user.'], 400) : $app->json($user, 201);
        });

        return $app;
    },
    'run' => static function (Engine $app): void {
        $app->start();
    },
];
