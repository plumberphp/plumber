<?php

declare(strict_types=1);

namespace App\Extension\RateLimit;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface;
use App\Extension\RateLimit\Middleware\Throttle;
use App\Extension\RateLimit\Store\PdoRateLimitStore;
use App\Shared\Contract\ClockInterface;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;

/**
 * Binds the Throttle middleware with its limit, and the store it counts in; add Throttle to the routes it limits:
 *
 *     $app->extend(new RateLimiting(limit: 120, window: 60));   // 120 requests a minute per caller
 *     $app->group('/v1', $routes, middleware: [Authenticate::class, Throttle::class]);
 */
final readonly class RateLimiting implements ExtensionInterface
{
    /**
     * @param positive-int $limit
     * @param positive-int $window seconds
     * @param class-string<RateLimitStoreInterface> $store built by the container
     */
    public function __construct(
        private int $limit = 60,
        private int $window = 60,
        private string $store = PdoRateLimitStore::class,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        [$limit, $window, $store] = [$this->limit, $this->window, $this->store];

        $app->container->set(RateLimitStoreInterface::class, static fn(
            Container $c,
        ): RateLimitStoreInterface => $c->make($store));
        $app->container->set(
            Throttle::class,
            static fn(Container $c): Throttle => new Throttle(
                $c->make(RateLimitStoreInterface::class),
                $c->make(ClockInterface::class),
                $limit,
                $window,
            ),
        );
    }
}
