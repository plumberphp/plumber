<?php

declare(strict_types=1);

use App\Extension\ApiAuth\ValueObject\ApiKeys;
use App\Extension\ApiAuth\ValueObject\Principal;
use App\Extension\Health\Contract\HealthCheckInterface;
use App\Extension\Health\Error\CheckFailed;
use App\Extension\Health\Health;
use App\Extension\Tracing\Tracing;
use App\Extension\Tracing\ValueObject\TraceContext;
use Plumber\App;
use Plumber\Result\Result;
use Plumber\Tests\Support\ErrorLog;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ServerRequestInterface;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * The example's extensions, each on an App of its own: what they register, and what a client sees.
 */
final readonly class ExamplePassingCheck implements HealthCheckInterface
{
    #[Override]
    public function check(): Result
    {
        return ok(null);
    }
}

final readonly class ExampleFailingCheck implements HealthCheckInterface
{
    #[Override]
    public function check(): Result
    {
        return err(new CheckFailed('The queue is unreachable.'));
    }
}

describe('Health', function (): void {
    it('answers live without running a check, ready with every check and its time', function (): void {
        $app = new App()->extend(new Health(['database' => ExamplePassingCheck::class, 'queue' => ExampleFailingCheck::class]));

        $live = $app->handle(Requests::make('GET', '/health/live'));
        $ready = $app->handle(Requests::make('GET', '/health/ready'));
        /** @var array{status: string, checks: array<string, list<array<string, mixed>>>} $body */
        $body = Requests::decode($ready);

        expect($live->getStatusCode())->toBe(200)
            ->and(Requests::decode($live))->toBe(['status' => 'pass'])
            ->and($ready->getStatusCode())->toBe(503)
            ->and($ready->getHeaderLine('Content-Type'))->toBe('application/health+json')
            ->and($ready->getHeaderLine('Cache-Control'))->toBe('no-store')
            ->and($body['status'])->toBe('fail')
            ->and($body['checks']['database:responseTime'][0])->toMatchArray(['status' => 'pass', 'observedUnit' => 'ms'])
            ->and($body['checks']['queue:responseTime'][0])->toMatchArray(['status' => 'fail', 'output' => 'The queue is unreachable.']);
    });

    it('is ready when every check passes', function (): void {
        $app = new App()->extend(new Health(['database' => ExamplePassingCheck::class]));

        expect($app->handle(Requests::make('GET', '/health/ready'))->getStatusCode())->toBe(200);
    });
});

describe('Tracing', function (): void {
    $app = static function (?TraceContext &$seen): App {
        $app = new App()->extend(new Tracing());
        $app->get('/work', static function (ServerRequestInterface $request) use (&$seen): string {
            $seen = $request->getAttribute(TraceContext::class);

            return 'done';
        });

        return $app;
    };

    it('continues the caller\'s trace with a span of its own, and logs it', function () use ($app): void {
        $seen = null;
        $response = null;
        $parent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

        $log = ErrorLog::capture(static function () use ($app, &$seen, &$response, $parent): void {
            $response = $app($seen)->handle(Requests::make('GET', '/work', ['traceparent' => $parent]));
        });

        expect($seen)->toBeInstanceOf(TraceContext::class)
            ->and($seen->traceId)->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($seen->parentId)->toBe('00f067aa0ba902b7')
            ->and($seen->spanId)->not->toBe('00f067aa0ba902b7')
            ->and($response->getHeaderLine('traceresponse'))->toBe($seen->header())
            ->and($response->getHeaderLine('Server-Timing'))->toStartWith('app;dur=')
            ->and($log)->toContain('GET /work 200')->toContain("trace={$seen->traceId} span={$seen->spanId}");
    });

    it('starts a trace when the header is missing, malformed or all zeros, and traces errors too', function (string $header) use ($app): void {
        $seen = null;
        $response = null;
        ErrorLog::capture(static function () use ($app, &$seen, &$response, $header): void {
            $response = $app($seen)->handle(Requests::make('GET', '/work', $header === '' ? [] : ['traceparent' => $header]));
        });
        $missing = null;
        ErrorLog::capture(static function () use ($app, &$missing): void {
            $none = null;
            $missing = $app($none)->handle(Requests::make('GET', '/nope'));
        });

        expect($seen->parentId)->toBeNull()
            ->and($seen->traceId)->toMatch('/^[0-9a-f]{32}$/')
            ->and($response->getHeaderLine('traceresponse'))->toBe($seen->header())
            ->and($missing->getStatusCode())->toBe(404)
            ->and($missing->getHeaderLine('traceresponse'))->toMatch('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/');
    })->with([
        'missing' => [''],
        'malformed' => ['00-nope'],
        'zero trace id' => ['00-00000000000000000000000000000000-00f067aa0ba902b7-01'],
        'zero parent id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'],
    ]);
});

describe('ApiKeys', function (): void {
    it('finds a key\'s principal by the key, never by its name', function (): void {
        $keys = ApiKeys::parse(' ci:k1:users:read users:write ; dashboard:k2:users:read ;');

        expect($keys->find('k1'))->toEqual(new Principal('ci', ['users:read', 'users:write']))
            ->and($keys->find('k2')?->can('users:write'))->toBeFalse()
            ->and($keys->find('ci'))->toBeNull()
            ->and($keys->find(''))->toBeNull()
            ->and(ApiKeys::parse('')->find('k1'))->toBeNull();
    });

    it('refuses an entry without a key, and a key used twice', function (string $setting, string $message): void {
        expect(static fn(): ApiKeys => ApiKeys::parse($setting))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'no key' => ['ci', 'needs a name and a key'],
        'empty key' => ['ci::users:read', 'needs a name and a key'],
        'shared key' => ['a:same:x;b:same:y', 'API keys "a" and "b" are the same key.'],
    ]);
});
