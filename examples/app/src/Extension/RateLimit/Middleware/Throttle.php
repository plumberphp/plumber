<?php

declare(strict_types=1);

namespace App\Extension\RateLimit\Middleware;

use App\Extension\ApiAuth\ValueObject\Principal;
use App\Extension\RateLimit\Contract\RateLimitStoreInterface;
use App\Shared\Contract\ClockInterface;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * At most $limit requests per caller in each $window seconds (a fixed window). Every answer carries the IETF
 * RateLimit-Policy and RateLimit headers (quota, remaining, seconds to the reset); past the limit, 429 with
 * Retry-After. The caller is the API key's Principal behind Authenticate, the client's address in front of it.
 */
final readonly class Throttle implements MiddlewareInterface
{
    /**
     * @param positive-int $limit
     * @param positive-int $window seconds
     */
    public function __construct(
        private RateLimitStoreInterface $store,
        private ClockInterface $clock,
        private int $limit,
        private int $window,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $now = $this->clock->now()->getTimestamp();
        $start = $now - ($now % $this->window);
        $reset = $start + $this->window - $now;

        $hits = $this->store->hit(self::bucket($request), $start);
        $headers = [
            'RateLimit-Policy' => "\"default\";q={$this->limit};w={$this->window}",
            'RateLimit' => '"default";r=' . max(0, $this->limit - $hits) . ";t={$reset}",
        ];

        if ($hits > $this->limit) {
            throw new HttpException(429, "Rate limit reached: retry in {$reset} seconds.", [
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

    private static function bucket(ServerRequestInterface $request): string
    {
        // @mago-expect analysis:mixed-assignment
        $principal = $request->getAttribute(Principal::class);
        if ($principal instanceof Principal) {
            return "key:{$principal->name}";
        }

        $server = $request->getServerParams();

        return 'ip:' . (is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '');
    }
}
