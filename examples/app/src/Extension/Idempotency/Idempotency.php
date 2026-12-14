<?php

declare(strict_types=1);

namespace App\Extension\Idempotency;

use App\{
    Extension\Idempotency\Contract\IdempotencyStoreInterface as IdempotencyStore,
    Extension\Idempotency\Store\PdoIdempotencyStore
};
use Plumber\{App, Container\Container, Contract\ExtensionInterface as Extension};

/**
 * Binds the store the Idempotent middleware keeps its keys in; add the middleware to the routes that need it:
 *
 *     $app->extend(new Idempotency());                                   // PdoIdempotencyStore
 *     $app->extend(new Idempotency(InMemoryIdempotencyStore::class));    // tests, one worker
 *     $app->group('/v1', $routes, middleware: [Authenticate::class, Idempotent::class]);
 */
final readonly class Idempotency implements Extension
{
    /**
     * @param class-string<IdempotencyStore> $store built by the container
     */
    public function __construct(
        private string $store = PdoIdempotencyStore::class,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        $store = $this->store;
        $app->container->set(IdempotencyStore::class, static fn(Container $c): IdempotencyStore => $c->make($store));
    }
}
