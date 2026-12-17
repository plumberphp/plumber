<?php

declare(strict_types=1);

namespace App\Extension\RateLimit;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use App\Extension\RateLimit\Middleware\{StreamThrottle, Throttle};
use App\Extension\RateLimit\Store\PdoRateLimitStore;
use App\Shared\Contract\ClockInterface as Clock;
use Plumber\{App, Container\Container, Contract\ExtensionInterface as Extension};

/**
 * Binds the Throttle middleware with its limit, and the store it counts in; add Throttle to the routes it limits
 * (and StreamThrottle, which caps how many streams a caller opens per window, to the routes that stream):
 *
 *     $app->extend(new RateLimiting(limit: 120, window: 60));   // 120 requests a minute per caller
 *     $app->group('/v1', $routes, middleware: [Authenticate::class, Throttle::class]);
 */
final readonly class RateLimiting implements Extension
{
    /**
     * @param positive-int $limit
     * @param positive-int $window seconds
     * @param positive-int $streams streams a caller may open per window (StreamThrottle)
     * @param class-string<RateLimitStore> $store built by the container
     */
    public function __construct(
        private int $limit = 60,
        private int $window = 60,
        private int $streams = 6,
        private string $store = PdoRateLimitStore::class,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        [$limit, $window, $streams, $store] = [$this->limit, $this->window, $this->streams, $this->store];

        $app->container->set(RateLimitStore::class, static fn(Container $c): RateLimitStore => $c->make($store));
        $app->container->set(
            Throttle::class,
            static fn(Container $c): Throttle => new Throttle(
                $c->make(RateLimitStore::class),
                $c->make(Clock::class),
                $limit,
                $window,
            ),
        );
        $app->container->set(
            StreamThrottle::class,
            static fn(Container $c): StreamThrottle => new StreamThrottle(
                new Throttle(
                    $c->make(RateLimitStore::class),
                    $c->make(Clock::class),
                    $streams,
                    $window,
                    scope: 'stream:',
                ),
            ),
        );
    }
}
