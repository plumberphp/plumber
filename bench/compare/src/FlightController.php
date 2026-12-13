<?php

declare(strict_types=1);

namespace Bench;

use flight\Engine;

final readonly class FlightController
{
    public function __construct(
        private Engine $app,
        private Greeter $greeter,
    ) {}

    public function show(string $id): void
    {
        $this->app->json(['id' => (int) $id, 'greeting' => $this->greeter->greet("user {$id}")]);
    }

    public function create(): void
    {
        /** @var array{name: string} $body */
        $body = $this->app->request()->data->getData();

        $this->app->json(['id' => 1, 'name' => $body['name'], 'greeting' => $this->greeter->greet($body['name'])]);
    }
}
