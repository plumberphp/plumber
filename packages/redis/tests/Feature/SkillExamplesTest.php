<?php

declare(strict_types=1);

namespace Plumber\Redis\Tests\Feature\SkillExamples;

use ArrayObject;
use InvalidArgumentException;
use Plumber\App;
use Plumber\Contract\JobInterface;
use Plumber\Redis\Exception\InvalidKey;
use Plumber\Redis\Queue;
use Plumber\Redis\Redis;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;
use Plumber\ValueObject\RetryPolicy;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

require_once __DIR__ . '/../Support/redis.php';

// The samples of packages/redis/skills/plumber-redis/SKILL.md, run against the test server of compose.services.yaml.
// Change a sample there and change it here.

final class Mailer
{
    /** @var list<int> */
    public array $sent = [];
}

final readonly class SendInvoice implements JobInterface
{
    public function __construct(
        private Mailer $mailer,
    ) {}

    #[\Override]
    public function __invoke(array $payload): void
    {
        /** @var array{order: int} $payload */
        $this->mailer->sent[] = $payload['order'];
    }
}

final readonly class AlwaysFails implements JobInterface
{
    #[\Override]
    public function __invoke(array $payload): never
    {
        throw new RuntimeException('boom');
    }
}

function redisSkillApp(string $prefix, Mailer $mailer): App
{
    $app = TestApp::make(new RecordingLogger());
    $app->container->instance(Mailer::class, $mailer);

    return $app->extend(new Redis(redisDsn(), new RetryPolicy(maxAttempts: 2, backoffMs: 10, maxBackoffMs: 50), prefix: $prefix));
}

beforeEach(function (): void {
    $this->client = redisTestClient() ?? $this->markTestSkipped(
        'No Redis: docker compose -f compose.services.yaml up -d --wait',
    );
    $this->prefix = 'test:skill:' . bin2hex(random_bytes(4)) . ':';
    $this->mailer = new Mailer();
    $this->app = redisSkillApp($this->prefix, $this->mailer);
});

afterEach(function (): void {
    if (!isset($this->client)) {
        return;
    }

    $keys = $this->client->keys($this->prefix . '*');
    $keys === [] || $this->client->del($keys);
});

describe('plumber-redis skill: the extension', function (): void {
    it('binds the client, the PSR-16 cache and the queue', function (): void {
        $container = $this->app->container;

        expect($container->get(ClientInterface::class))
            ->toBeInstanceOf(ClientInterface::class)
            ->and($container->get(CacheInterface::class))
            ->toBeInstanceOf(CacheInterface::class)
            ->and($container->get(Queue::class))
            ->toBeInstanceOf(Queue::class);
    });
});

describe('plumber-redis skill: the cache', function (): void {
    it('stores JSON values, answers objects as arrays, and clears only its own prefix', function (): void {
        $cache = $this->app->container->get(CacheInterface::class);
        $this->client->set($this->prefix . 'queue:keep', 'x');

        $cache->set('user.1', ['name' => 'Ada'], 300);
        $cache->set('obj', new ArrayObject(['a' => 1]));
        $cache->clear();
        $cache->set('user.2', ['name' => 'Grace'], 300);

        expect($cache->get('user.2'))
            ->toBe(['name' => 'Grace'])
            ->and($cache->has('user.2'))
            ->toBeTrue()
            ->and($cache->get('user.1', 'miss'))
            ->toBe('miss')
            ->and($this->client->get($this->prefix . 'queue:keep'))
            ->toBe('x');
        $cache->delete('user.2');
        expect($cache->has('user.2'))->toBeFalse();
    });

    it('refuses a key with a reserved character, a colon too', function (): void {
        $cache = $this->app->container->get(CacheInterface::class);

        expect(static fn() => $cache->set('user:1', 1))->toThrow(InvalidKey::class);
    });

    it('reads a stored value that is not JSON as a miss', function (): void {
        $cache = $this->app->container->get(CacheInterface::class);
        $this->client->set($this->prefix . 'cache:raw', 'not json {');

        expect($cache->get('raw', 'miss'))->toBe('miss');
    });
});

describe('plumber-redis skill: the queue', function (): void {
    it('dispatches a job, recovers at start-up and runs it with the container\'s services', function (): void {
        $queue = $this->app->container->make(Queue::class);

        $queue->dispatch(SendInvoice::class, ['order' => 7], 'mail', delayMs: 0);
        $recovered = $queue->recover('mail');
        $handled = $queue->run('mail', maxJobs: 1_000, idle: 0.2);

        expect($recovered)
            ->toBe(0)
            ->and($handled)
            ->toBe(1)
            ->and($this->mailer->sent)
            ->toBe([7]);
    });

    it('refuses a class that is not a job', function (): void {
        $queue = $this->app->container->make(Queue::class);

        expect(static fn() => $queue->dispatch(ArrayObject::class))->toThrow(InvalidArgumentException::class);
    });

    it('parks a job that keeps failing, readable with failed()', function (): void {
        $queue = $this->app->container->make(Queue::class);
        $queue->dispatch(AlwaysFails::class, ['n' => 1], 'mail');

        $handled = $queue->run('mail', maxJobs: 2, idle: 5.0);

        expect($handled)
            ->toBe(2)
            ->and($queue->failed('mail'))
            ->toHaveCount(1)
            ->and($queue->failed('mail')[0]['error'])
            ->toContain('boom');
    });

    it('parks an entry that is not a job envelope as {raw, error}', function (): void {
        $queue = $this->app->container->make(Queue::class);
        $this->client->rpush($this->prefix . 'queue:mail', ['not json']);

        $queue->run('mail', idle: 0.2);

        expect($queue->failed('mail')[0])->toHaveKeys(['raw', 'error']);
    });
});

describe('plumber-redis skill: worker mode', function (): void {
    it('ends the MULTI a failed request left open, and transaction() commits on the same connection', function (): void {
        $prefix = $this->prefix;
        $this->app->outerMiddleware(\Plumber\Redis\Middleware\ResetConnection::class);
        $this->app->get('/fails', static function (ClientInterface $client) use ($prefix): never {
            $client->multi();
            $client->set("{$prefix}lost", '1');

            throw new RuntimeException('failed inside the transaction');
        });
        $this->app->get('/pays', static function (ClientInterface $client) use ($prefix): array {
            $client->transaction(static function ($tx) use ($prefix): void {
                $tx->set("{$prefix}paid", '1');
            });

            return ['paid' => true];
        });

        $this->app->handle(\Plumber\Tests\Support\Requests::make('GET', '/fails'));
        $paid = $this->app->handle(\Plumber\Tests\Support\Requests::make('GET', '/pays'));

        expect($paid->getStatusCode())
            ->toBe(200)
            ->and($this->client->get("{$prefix}paid"))
            ->toBe('1')
            ->and($this->client->exists("{$prefix}lost"))
            ->toBe(0);
    });
});
