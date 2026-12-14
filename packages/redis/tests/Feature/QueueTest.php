<?php

declare(strict_types=1);

use Plumber\Container\Container;
use Plumber\Redis\Queue;
use Plumber\Tests\Support\RecordingLogger;

require_once __DIR__ . '/../Support/redis.php';

final class RedisRecorder
{
    /** @var list<array<array-key, mixed>> */
    public static array $seen = [];

    public static int $failures = 0;
}

final class RedisRecord
{
    public function __invoke(array $payload): void
    {
        RedisRecorder::$seen[] = $payload;
    }
}

final class RedisBoom
{
    public function __invoke(array $payload): never
    {
        ++RedisRecorder::$failures;

        throw new RuntimeException('boom');
    }
}

beforeEach(function (): void {
    $this->redis = redisTestClient() ?? $this->markTestSkipped(
        'No Redis: docker compose -f compose.services.yaml up -d --wait',
    );
    RedisRecorder::$seen = [];
    RedisRecorder::$failures = 0;
    $this->prefix = 'test:' . bin2hex(random_bytes(4)) . ':';
    $this->logger = new RecordingLogger();
    $this->queue = new Queue(
        $this->redis,
        new Container(),
        $this->logger,
        maxAttempts: 3,
        backoffMs: 20,
        prefix: $this->prefix,
    );
});

afterEach(function (): void {
    if (!isset($this->redis)) {
        return;
    }

    $keys = $this->redis->keys($this->prefix . '*');
    $keys === [] || $this->redis->del($keys);
});

it('runs jobs first in, first out, then stops when idle', function (): void {
    $this->queue->push(RedisRecord::class, ['n' => 1]);
    $this->queue->push(RedisRecord::class, ['n' => 2]);

    expect($this->queue->size())
        ->toBe(2)
        ->and($this->queue->work(idle: 0.2))
        ->toBe(2)
        ->and(RedisRecorder::$seen)
        ->toBe([['n' => 1], ['n' => 2]])
        ->and($this->queue->size())
        ->toBe(0)
        ->and($this->redis->llen("{$this->prefix}default:processing"))
        ->toBe(0);
});

it('stops after the requested number of jobs', function (): void {
    foreach ([1, 2, 3] as $n) {
        $this->queue->push(RedisRecord::class, ['n' => $n]);
    }

    expect($this->queue->work(maxJobs: 2))->toBe(2)->and($this->queue->size())->toBe(1);
});

it('keeps queues apart', function (): void {
    $this->queue->push(RedisRecord::class, ['n' => 1], 'mail');

    expect($this->queue->work('default', idle: 0.1))->toBe(0)->and($this->queue->work('mail', idle: 0.1))->toBe(1);
});

it('holds a delayed job back until it is due', function (): void {
    $this->queue->push(RedisRecord::class, ['late' => true], delayMs: 300);

    expect($this->queue->work(idle: 0.1))->toBe(0);
    usleep(350_000);

    expect($this->queue->work(maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(RedisRecorder::$seen)
        ->toBe([['late' => true]]);
});

it('retries a failing job with backoff, then moves it to failed with the error', function (): void {
    $this->queue->push(RedisBoom::class, ['order' => 7]);

    expect($this->queue->work(maxJobs: 3, idle: 5.0))
        ->toBe(3)
        ->and(RedisRecorder::$failures)
        ->toBe(3)
        ->and($this->queue->failed())
        ->toHaveCount(1)
        ->and($this->queue->failed()[0]['payload'])
        ->toBe(['order' => 7])
        ->and($this->queue->failed()[0]['error'])
        ->toContain('boom')
        ->and($this->logger->at('error'))
        ->toHaveCount(1);
});

it('fails a job whose handler is not invokable', function (): void {
    $queue = new Queue($this->redis, new Container(), $this->logger, maxAttempts: 1, prefix: $this->prefix);
    $queue->push(stdClass::class);

    expect($queue->work(maxJobs: 1))->toBe(1)->and($queue->failed()[0]['error'])->toContain('not invokable');
});

it('puts back the job a crashed worker left half-done', function (): void {
    $this->queue->push(RedisRecord::class, ['n' => 1]);
    // A worker took the job and died: it sits in the processing list.
    $this->redis->lmove("{$this->prefix}default", "{$this->prefix}default:processing", 'RIGHT', 'LEFT');

    expect($this->queue->size())
        ->toBe(0)
        ->and($this->queue->recover())
        ->toBe(1)
        ->and($this->queue->work(maxJobs: 1))
        ->toBe(1)
        ->and(RedisRecorder::$seen)
        ->toBe([['n' => 1]]);
});

it('parks an unreadable job in failed instead of crashing the worker', function (): void {
    $this->redis->lpush("{$this->prefix}default", ['{not json']);

    expect($this->queue->work(maxJobs: 1))
        ->toBe(1)
        ->and($this->queue->failed()[0]['raw'])
        ->toBe('{not json')
        ->and($this->redis->llen("{$this->prefix}default:processing"))
        ->toBe(0);
});

it('caps the backoff shift so a high attempt count cannot overflow', function (): void {
    $queue = new Queue(
        $this->redis,
        new Container(),
        $this->logger,
        maxAttempts: 100,
        backoffMs: 1_000,
        prefix: $this->prefix,
    );
    $envelope = json_encode(['id' => 'x', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => 69]);
    $this->redis->lpush("{$this->prefix}default", [$envelope]);

    $before = (int) (microtime(true) * 1_000);
    $queue->work(maxJobs: 1);

    $scores = $this->redis->zrange("{$this->prefix}default:delayed", 0, -1, ['withscores' => true]);
    expect($queue->size())->toBe(0)->and($scores)->toHaveCount(1);
    // 1000 ms << 20 is 12 days: the default maxBackoffMs (1 h) holds it, however high the attempt count.
    expect((float) array_values($scores)[0] - $before)->toBeGreaterThan(3_500_000.0)->toBeLessThanOrEqual(3_605_000.0);
});

it('caps the delay of a retry at maxBackoffMs, even for a huge backoffMs', function (): void {
    $queue = new Queue(
        $this->redis,
        new Container(),
        $this->logger,
        maxAttempts: 100,
        backoffMs: PHP_INT_MAX,
        prefix: $this->prefix,
        maxBackoffMs: 60_000,
    );
    $envelope = json_encode(['id' => 'x', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => 30]);
    $this->redis->lpush("{$this->prefix}default", [$envelope]);

    $before = (int) (microtime(true) * 1_000);
    $queue->work(maxJobs: 1);

    $scores = $this->redis->zrange("{$this->prefix}default:delayed", 0, -1, ['withscores' => true]);
    expect($queue->size())->toBe(0)->and($scores)->toHaveCount(1);
    expect((float) array_values($scores)[0] - $before)->toBeGreaterThan(55_000.0)->toBeLessThanOrEqual(65_000.0);
});

it('parks a job that is not a job envelope instead of retrying it', function (): void {
    $this->redis->lpush("{$this->prefix}default", ['{"foo":1}']);

    expect($this->queue->work(maxJobs: 1))->toBe(1)
        ->and($this->queue->failed())->toHaveCount(1)
        ->and($this->redis->zcard("{$this->prefix}default:delayed"))->toBe(0);
});

it('counts a crash as an attempt on recover() and parks a job that keeps killing its worker', function (): void {
    $key = "{$this->prefix}default:processing";
    $this->redis->lpush($key, [json_encode(['id' => 'a', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => 1])]);
    expect($this->queue->recover())->toBe(1);
    $job = json_decode((string) $this->redis->rpop("{$this->prefix}default"), true);
    expect($job['attempts'])->toBe(2);

    $this->redis->lpush($key, [json_encode($job)]);

    expect($this->queue->recover())->toBe(0)
        ->and($this->queue->size())->toBe(0)
        ->and($this->queue->failed())->toHaveCount(1);
});
