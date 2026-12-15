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
    // Every start() pushes Flight's error and exception handlers onto PHP's handler stacks (Engine's before('start')
    // hook): in a worker that reuses the Engine they pile up, about 470 bytes per request, until the container's memory
    // limit. Popping them after each request keeps the stacks flat, as php-fpm's fresh process would.
    'run' => static function (Engine $app): void {
        try {
            $app->start();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
    },
];
