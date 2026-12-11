<?php

declare(strict_types=1);

namespace App\Extension\Health;

use App\Extension\Health\Contract\HealthCheckInterface;
use Plumber\App;
use Plumber\Contract\ExtensionInterface;
use Plumber\Http\Responder;
use Psr\Http\Message\ResponseInterface;

/**
 * Liveness and readiness, in the Health Check Response Format (application/health+json, an IETF draft that
 * Kubernetes-style probes and load balancers read by status code alone):
 *
 * - GET /health/live: 200 while the process can answer at all. Restart it when this fails.
 * - GET /health/ready: runs every check; 200 when all pass, 503 when one fails. Send no traffic while it fails.
 *
 *     $app->extend(new Health(['database' => DatabaseCheck::class]));
 */
final readonly class Health implements ExtensionInterface
{
    public const string MEDIA_TYPE = 'application/health+json';

    /**
     * @param array<string, class-string<HealthCheckInterface>> $checks name => check, built by the container
     */
    public function __construct(
        private array $checks = [],
        private string $prefix = '/health',
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        $container = $app->container;
        $checks = $this->checks;

        $app->get("{$this->prefix}/live", static fn(Responder $responder): ResponseInterface => self::respond(
            $responder,
            ['status' => 'pass'],
            200,
        ))->name('health.live');

        $app->get("{$this->prefix}/ready", static function (Responder $responder) use (
            $container,
            $checks,
        ): ResponseInterface {
            $results = [];
            $passed = true;
            foreach ($checks as $name => $class) {
                $started = hrtime(true);
                $outcome = $container->make($class)->check();
                $passed = $passed && $outcome->isOk();
                $result = [
                    'status' => $outcome->isOk() ? 'pass' : 'fail',
                    'observedValue' => round((hrtime(true) - $started) / 1e6, precision: 2),
                    'observedUnit' => 'ms',
                ];
                if ($outcome->isErr()) {
                    $result['output'] = $outcome->unwrapErr()->output;
                }

                $results["{$name}:responseTime"] = [$result];
            }

            return self::respond(
                $responder,
                ['status' => $passed ? 'pass' : 'fail', 'checks' => $results],
                $passed ? 200 : 503,
            );
        })->name('health.ready');
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function respond(Responder $responder, array $body, int $status): ResponseInterface
    {
        // Never cached: a probe must see the state now.
        return $responder
            ->json($body, $status, ['Cache-Control' => 'no-store'])
            ->withHeader('Content-Type', self::MEDIA_TYPE);
    }
}
