<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Contract\ExtensionInterface;
use Plumber\Http\Factory\HttpFactory;

describe('App extensions', function (): void {
    it('lets each extension register services and routes on the app, in order', function (): void {
        $order = new ArrayObject();
        $binds = new class($order) implements ExtensionInterface {
            public function __construct(
                private ArrayObject $order,
            ) {}

            public function register(App $app): void
            {
                $this->order[] = 'binds';
                $app->container->instance('greeting', 'hello');
            }
        };
        $routes = new class($order) implements ExtensionInterface {
            public function __construct(
                private ArrayObject $order,
            ) {}

            public function register(App $app): void
            {
                $this->order[] = 'routes';
                $app->get('/greet', static fn(): array => ['message' => $app->container->get('greeting')]);
            }
        };

        $app = new App();
        $returned = $app->extend($binds, $routes);
        $response = $app->handle(new HttpFactory()->createServerRequest('GET', '/greet'));

        expect($returned)->toBe($app)
            ->and($order->getArrayCopy())->toBe(['binds', 'routes'])
            ->and(json_decode((string) $response->getBody(), true))->toBe(['message' => 'hello']);
    });
});
