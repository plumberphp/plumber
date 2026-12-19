<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Middleware;

use App\Extension\ApiAuth\ValueObject\Principal;
use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use App\Shared\Contract\ClockInterface as Clock;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * At most $limit requests per caller in each $window seconds (a fixed window). Every answer carries the IETF
 * RateLimit-Policy and RateLimit headers (quota, remaining, seconds to the reset); past the limit, 429 with
 * Retry-After. A $scope keeps a second Throttle's counts apart from this one's. The caller is the API key's Principal behind Authenticate, the client's address in front of it.
 */
final readonly class Throttle implements Middleware
{
    /**
     * @param positive-int $limit
     * @param positive-int $window seconds
     */
    public function __construct(
        private RateLimitStore $store,
        private Clock $clock,
        private int $limit,
        private int $window,
        private string $scope = '',
    ) {}

    // #region process
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $now = $this->clock->now()->getTimestamp();
        $start = $now - ($now % $this->window);
        $reset = $start + $this->window - $now;

        $hits = $this->store->hit($this->bucket($request), $start, $this->window);
        $headers = [
            'RateLimit-Policy' => "\"default\";q={$this->limit};w={$this->window}",
            'RateLimit' => '"default";r=' . max(0, $this->limit - $hits) . ";t={$reset}",
        ];

        if ($hits > $this->limit) {
            throw new HttpException(Status::TooManyRequests, "Rate limit reached: retry in {$reset} seconds.", [
                ...$headers,
                'Retry-After' => (string) $reset,
            ]);
        }

        $response = $handler->handle($request);
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    // #endregion process

    private function bucket(Request $request): string
    {
        $principal = Principal::of($request);
        if ($principal !== null) {
            return "{$this->scope}key:{$principal->name}";
        }

        $server = $request->getServerParams();

        return "{$this->scope}ip:" . (is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '');
    }
}
