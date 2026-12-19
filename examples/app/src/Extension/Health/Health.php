<?php

declare(strict_types=1);

namespace App\Extension\Health;

use App\Extension\Health\Contract\HealthCheckInterface as HealthCheck;
use App\Extension\Health\Error\CheckFailed;
use Plumber\{App, Contract\ExtensionInterface as Extension, Http\Enum\Status, Http\Responder};
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Liveness and readiness, in the Health Check Response Format (application/health+json, an IETF draft that
 * Kubernetes-style probes and load balancers read by status code alone):
 *
 * - GET /health/live: 200 while the process can answer at all. Restart it when this fails.
 * - GET /health/ready: runs every check; 200 when all pass, 503 when one fails. Send no traffic while it fails.
 *
 *     $app->extend(new Health(['database' => DatabaseCheck::class]));
 */
final readonly class Health implements Extension
{
    public const string MEDIA_TYPE = 'application/health+json';

    /**
     * @param array<string, class-string<HealthCheck>> $checks name => check, built by the container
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

        $app->get("{$this->prefix}/live", static fn(Responder $responder): Response => self::respond(
            $responder,
            ['status' => 'pass'],
            Status::Ok,
        ))->name('health.live');

        // #region ready
        $app->get("{$this->prefix}/ready", static function (Responder $responder) use ($container, $checks): Response {
            $results = [];
            $passed = true;
            foreach ($checks as $name => $class) {
                $started = hrtime(true);
                $failure = $container
                    ->make($class)
                    ->check()
                    ->match(static fn(): null => null, static fn(CheckFailed $failed): string => $failed->output);
                $passed = $passed && $failure === null;
                $result = [
                    'status' => $failure === null ? 'pass' : 'fail',
                    'observedValue' => round((hrtime(true) - $started) / 1e6, precision: 2),
                    'observedUnit' => 'ms',
                ];
                if ($failure !== null) {
                    $result['output'] = $failure;
                }

                $results["{$name}:responseTime"] = [$result];
            }

            return self::respond(
                $responder,
                ['status' => $passed ? 'pass' : 'fail', 'checks' => $results],
                $passed ? Status::Ok : Status::ServiceUnavailable,
            );
        })->name('health.ready');

        // #endregion ready
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function respond(Responder $responder, array $body, Status $status): Response
    {
        // Never cached: a probe must see the state now.
        return $responder
            ->json($body, $status, ['Cache-Control' => 'no-store'])
            ->withHeader('Content-Type', self::MEDIA_TYPE);
    }
}
