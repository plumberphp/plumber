<?php

declare(strict_types=1);

use Plumber\Container\Container;
use Plumber\Contract\JobInterface;
use Plumber\Redis\Queue;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\ValueObject\RetryPolicy;

require_once __DIR__ . '/../Support/redis.php';

final class RedisRecorder
{
    /** @var list<array<array-key, mixed>> */
    public static array $seen = [];

    public static int $failures = 0;
}

final class RedisRecord implements JobInterface
{
    public function __invoke(array $payload): void
    {
        RedisRecorder::$seen[] = $payload;
    }
}

final class RedisBoom implements JobInterface
{
    public function __invoke(array $payload): never
    {
        ++RedisRecorder::$failures;

        throw new RuntimeException('boom');
    }
}

/** Fails inside a transaction it opened with a bare multi(), on the client the queue shares. */
final readonly class RedisLeaveMulti implements JobInterface
{
    public function __construct(
        private Predis\ClientInterface $redis,
    ) {}

    public function __invoke(array $payload): never
    {
        $this->redis->multi();
        $this->redis->set($payload['key'], 'half-done');

        throw new RuntimeException('failed inside the transaction');
    }
}

/** Switches the shared client to another database, and succeeds. */
final readonly class RedisLeaveSelect implements JobInterface
{
    public function __construct(
        private Predis\ClientInterface $redis,
    ) {}

    public function __invoke(array $payload): void
    {
        $this->redis->select($payload['database']);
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
        new RetryPolicy(maxAttempts: 3, backoffMs: 20),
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
    $this->queue->dispatch(RedisRecord::class, ['n' => 1]);
    $this->queue->dispatch(RedisRecord::class, ['n' => 2]);

    expect($this->queue->size())
        ->toBe(2)
        ->and($this->queue->run(idle: 0.2))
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
        $this->queue->dispatch(RedisRecord::class, ['n' => $n]);
    }

    expect($this->queue->run(maxJobs: 2))->toBe(2)->and($this->queue->size())->toBe(1);
});

it('keeps queues apart', function (): void {
    $this->queue->dispatch(RedisRecord::class, ['n' => 1], 'mail');

    expect($this->queue->run('default', idle: 0.1))->toBe(0)->and($this->queue->run('mail', idle: 0.1))->toBe(1);
});

it('holds a delayed job back until it is due', function (): void {
    $this->queue->dispatch(RedisRecord::class, ['late' => true], delayMs: 300);

    expect($this->queue->run(idle: 0.1))->toBe(0);
    usleep(350_000);

    expect($this->queue->run(maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(RedisRecorder::$seen)
        ->toBe([['late' => true]]);
});

it('retries a failing job with backoff, then moves it to failed with the error', function (): void {
    $this->queue->dispatch(RedisBoom::class, ['order' => 7]);

    expect($this->queue->run(maxJobs: 3, idle: 5.0))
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

it('refuses to dispatch a class that is not a job, and queues nothing', function (): void {
    expect(fn() => $this->queue->dispatch(ArrayObject::class))
        ->toThrow(InvalidArgumentException::class, 'ArrayObject is not a job: implement Plumber\\Contract\\JobInterface.')
        ->and($this->queue->size())->toBe(0);
});

it('parks a queued class that is not a job, without asking the container for it', function (): void {
    $container = new class implements Psr\Container\ContainerInterface {
        /** @var list<string> */
        public array $asked = [];

        public function get(string $id): mixed
        {
            $this->asked[] = $id;

            return new ArrayObject();
        }

        public function has(string $id): bool
        {
            return true;
        }
    };
    $queue = new Queue($this->redis, $container, $this->logger, prefix: $this->prefix);
    $this->redis->lpush("{$this->prefix}default", [
        json_encode(['id' => 'x', 'job' => ArrayObject::class, 'payload' => [], 'attempts' => 0]),
    ]);

    expect($queue->run(maxJobs: 1))->toBe(1)
        ->and($container->asked)->toBe([])
        ->and($queue->failed()[0]['error'])->toBe('ArrayObject is not a job: it does not implement Plumber\\Contract\\JobInterface.')
        ->and($queue->size())->toBe(0)
        ->and($this->logger->at('error'))->toHaveCount(1);
});

it('puts back the job a crashed worker left half-done', function (): void {
    $this->queue->dispatch(RedisRecord::class, ['n' => 1]);
    // A worker took the job and died: it sits in the processing list.
    $this->redis->lmove("{$this->prefix}default", "{$this->prefix}default:processing", 'RIGHT', 'LEFT');

    expect($this->queue->size())
        ->toBe(0)
        ->and($this->queue->recover())
        ->toBe(1)
        ->and($this->queue->run(maxJobs: 1))
        ->toBe(1)
        ->and(RedisRecorder::$seen)
        ->toBe([['n' => 1]]);
});

it('parks an unreadable job in failed instead of crashing the worker', function (): void {
    $this->redis->lpush("{$this->prefix}default", ['{not json']);

    expect($this->queue->run(maxJobs: 1))
        ->toBe(1)
        ->and($this->queue->failed()[0]['raw'])
        ->toBe('{not json')
        ->and($this->redis->llen("{$this->prefix}default:processing"))
        ->toBe(0);
});

it('delays a retry as its RetryPolicy says, never past maxBackoffMs', function (): void {
    $queue = new Queue(
        $this->redis,
        new Container(),
        $this->logger,
        new RetryPolicy(maxAttempts: 100, backoffMs: 1_000),
        prefix: $this->prefix,
    );
    $envelope = json_encode(['id' => 'x', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => 69]);
    $this->redis->lpush("{$this->prefix}default", [$envelope]);

    $before = (int) (microtime(true) * 1_000);
    $queue->run(maxJobs: 1);

    $scores = $this->redis->zrange("{$this->prefix}default:delayed", 0, -1, ['withscores' => true]);
    expect($queue->size())->toBe(0)->and($scores)->toHaveCount(1);
    // 1000 ms << 20 is 12 days: the default maxBackoffMs (1 h) holds it, however high the attempt count.
    expect((float) array_values($scores)[0] - $before)->toBeGreaterThan(3_500_000.0)->toBeLessThanOrEqual(3_605_000.0);
});

it('parks a job that is not a job envelope instead of retrying it', function (): void {
    $this->redis->lpush("{$this->prefix}default", ['{"foo":1}']);

    expect($this->queue->run(maxJobs: 1))->toBe(1)
        ->and($this->queue->failed())->toHaveCount(1)
        ->and($this->redis->zcard("{$this->prefix}default:delayed"))->toBe(0);
});

it('parks an envelope with a negative attempt count without running it, on run() and on recover()', function (int $attempts): void {
    $raw = json_encode(['id' => 'x', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => $attempts]);
    $this->redis->lpush("{$this->prefix}default", [$raw]);
    $this->redis->lpush("{$this->prefix}default:processing", [$raw]); // and one a crashed worker left behind

    expect($this->queue->recover())->toBe(1)
        ->and($this->queue->run(maxJobs: 2))->toBe(2)
        ->and(RedisRecorder::$failures)->toBe(0)
        ->and(array_column($this->queue->failed(), 'raw'))->toBe([$raw, $raw])
        ->and($this->queue->size())->toBe(0)
        ->and($this->redis->zcard("{$this->prefix}default:delayed"))->toBe(0);
})->with([-1, PHP_INT_MIN]);

it('parks an envelope it could not write back, a number JSON cannot hold, without running it', function (): void {
    // 1e400 decodes to INF, which json_encode() refuses: a retry, a park or recover() would throw after the job ran.
    $raw = '{"id":"x","job":' . json_encode(RedisBoom::class) . ',"payload":{"total":1e400},"attempts":0}';
    $this->redis->lpush("{$this->prefix}default:processing", [$raw]);

    expect($this->queue->recover())->toBe(1)
        ->and($this->queue->run(maxJobs: 1))->toBe(1)
        ->and(RedisRecorder::$failures)->toBe(0)
        ->and($this->queue->failed()[0]['raw'])->toBe($raw);
});

it('keeps the newest 10,000 entries in failed, whoever parks them', function (): void {
    $failed = "{$this->prefix}default:failed";
    $this->redis->lpush($failed, array_map(static fn(int $n): string => json_encode(['n' => $n]), range(1, 10_000)));
    $this->redis->lpush("{$this->prefix}default:processing", [
        json_encode(['id' => 'r', 'job' => RedisBoom::class, 'payload' => [], 'attempts' => 2]),
    ]);
    $this->redis->lpush("{$this->prefix}default", ['{not json']);

    expect($this->queue->recover())->toBe(0) // out of attempts: parked by recover()
        ->and($this->queue->run(maxJobs: 1))->toBe(1) // unreadable: parked by the worker
        ->and($this->redis->llen($failed))->toBe(10_000)
        ->and(json_decode($this->redis->lindex($failed, 0), true)['raw'])->toBe('{not json')
        ->and(json_decode($this->redis->lindex($failed, 1), true)['id'])->toBe('r')
        ->and($this->redis->lindex($failed, -1))->toBe('{"n":3}');
});

it('resets the shared connection after every job: a MULTI or SELECT a job left derails neither the worker nor the next job', function (): void {
    $container = new Container();
    $container->instance(Predis\ClientInterface::class, $this->redis);
    $queue = new Queue($this->redis, $container, $this->logger, new RetryPolicy(maxAttempts: 1), prefix: $this->prefix);
    $database = (int) ($this->redis->getConnection()->getParameters()->database ?? 0);
    $queue->dispatch(RedisLeaveMulti::class, ['key' => "{$this->prefix}half-done"]);
    $queue->dispatch(RedisLeaveSelect::class, ['database' => ($database + 1) % 16]);
    $queue->dispatch(RedisRecord::class, ['n' => 3]);

    expect($queue->run(maxJobs: 3, idle: 1.0))->toBe(3)
        ->and(RedisRecorder::$seen)->toBe([['n' => 3]])
        ->and($queue->failed())->toHaveCount(1)
        ->and($queue->size())->toBe(0)
        ->and($this->redis->llen("{$this->prefix}default:processing"))->toBe(0)
        ->and($this->redis->exists("{$this->prefix}half-done"))->toBe(0);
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
