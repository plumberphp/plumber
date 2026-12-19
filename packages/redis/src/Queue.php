<?php

declare(strict_types=1);

namespace Plumber\Redis;

use InvalidArgumentException;
use JsonException;
use Plumber\Contract\JobInterface;
use Plumber\Redis\Internal\Session;
use Plumber\ValueObject\RetryPolicy;
use Predis\ClientInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * A reliable job queue on Redis lists. A job is a JobInterface class the container builds, plus a JSON payload it is
 * called with. Keys, for queue `q` and the default prefix `plumber:queue:`:
 *
 * - `plumber:queue:q`: waiting jobs (push on the left, take from the right: first in, first out)
 * - `plumber:queue:q:processing`: the job being run. It leaves only when the handler finishes, so a crash loses
 *   nothing; call recover() once at start-up, with one worker per queue, to put such a job back.
 * - `plumber:queue:q:delayed`: a sorted set of jobs waiting for their time (delays and retry backoff)
 * - `plumber:queue:q:failed`: jobs that ran out of attempts, with the error, and jobs no worker can run; the newest
 *   10,000, so a flood of failures can't fill Redis
 *
 * Delivery is at least once: a job can run twice (a crash after the handler, before the removal), so handlers
 * must be idempotent. A failing job is retried as $retry says (by default 3 runs in all, 1 s then 2 s apart, see
 * RetryPolicy), then moved to `failed`.
 * After every job the worker ends what the job left on the shared connection (an open MULTI, another database), as
 * Middleware\ResetConnection does after a request.
 *
 * @phpstan-type Envelope array{id: string, job: class-string, payload: array<array-key, mixed>, attempts: int}
 */
// Reserve, ack, retry, park and recover are one state machine over Redis lists.
// @mago-expect lint:cyclomatic-complexity
final readonly class Queue
{
    /** Most delayed jobs moved to the queue per promotion. */
    private const int PROMOTE_BATCH = 100;

    /** Entries `failed` keeps: the newest, the oldest beyond them dropped. */
    private const int MAX_FAILED = 10_000;

    public function __construct(
        private ClientInterface $redis,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private RetryPolicy $retry = new RetryPolicy(),
        private string $prefix = 'plumber:queue:',
    ) {}

    /**
     * @param class-string<JobInterface> $job built by the container and called with $payload, in a worker
     * @param array<array-key, mixed> $payload must be JSON-encodable
     *
     * @return string the job id
     *
     * @throws InvalidArgumentException when $job is not a JobInterface class.
     * @throws JsonException when the payload is not JSON-encodable.
     */
    public function dispatch(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string
    {
        if (!is_a($job, JobInterface::class, allow_string: true)) {
            throw new InvalidArgumentException("{$job} is not a job: implement " . JobInterface::class . '.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->enqueue($queue, ['id' => $id, 'job' => $job, 'payload' => $payload, 'attempts' => 0], $delayMs);

        return $id;
    }

    /**
     * Puts a job a crashed worker left half-done back on the queue, counting the crash as an attempt: a job that kills
     * its worker every time ends in `failed` after `$retry->maxAttempts` runs instead of blocking the queue for ever.
     *
     * @return int jobs put back on the queue (jobs out of attempts go to `failed` and are not counted)
     */
    public function recover(string $queue = 'default'): int
    {
        $processing = "{$this->prefix}{$queue}:processing";
        $recovered = 0;
        while (($raw = $this->redis->lindex($processing, -1)) !== null) {
            $envelope = self::envelope($raw);
            if ($envelope === null) {
                $this->redis->rpush($this->prefix . $queue, [$raw]); // handle() parks what nobody can read
                ++$recovered;
            } elseif (++$envelope['attempts'] >= $this->retry->maxAttempts) {
                $this->fail($queue, $envelope + ['error' => 'The worker died while running the job.']);
            } else {
                $this->redis->rpush($this->prefix . $queue, [json_encode($envelope, JSON_THROW_ON_ERROR)]);
                ++$recovered;
            }

            // After the write: a crash in between runs the job twice, never zero times.
            $this->redis->lrem($processing, 1, $raw);
        }

        return $recovered;
    }

    /** @return int jobs waiting, delayed ones not counted */
    public function size(string $queue = 'default'): int
    {
        return $this->redis->llen($this->prefix . $queue);
    }

    /** @return list<array<string, mixed>> the jobs in `failed`, newest first */
    public function failed(string $queue = 'default'): array
    {
        /** @var list<string> $raw */
        $raw = $this->redis->lrange("{$this->prefix}{$queue}:failed", 0, -1);

        $jobs = [];
        foreach ($raw as $json) {
            /** @var array<string, mixed> $job */
            $job = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $jobs[] = $job;
        }

        return $jobs;
    }

    /**
     * Blocks, running jobs of $queue.
     *
     * @param int $maxJobs stop after this many (0: never): restart the process now and then to bound memory
     * @param float $idle stop after this many seconds without a job (0: wait for ever)
     *
     * @return int jobs taken off the queue, failed ones included
     */
    public function run(string $queue = 'default', int $maxJobs = 0, float $idle = 0.0): int
    {
        [$waiting, $processing] = [$this->prefix . $queue, "{$this->prefix}{$queue}:processing"];
        [$handled, $lastJob] = [0, microtime(true)];

        while ($maxJobs === 0 || $handled < $maxJobs) {
            $this->promote($queue);
            /** @var ?string $raw */
            $raw = $this->redis->blmove($waiting, $processing, 'RIGHT', 'LEFT', 1);
            if ($raw === null) {
                if ($idle > 0 && (microtime(true) - $lastJob) >= $idle) {
                    break;
                }

                continue;
            }

            $this->handle($queue, $raw);
            $this->redis->lrem($processing, 1, $raw);
            [$handled, $lastJob] = [$handled + 1, microtime(true)];
        }

        return $handled;
    }

    private function handle(string $queue, string $raw): void
    {
        try {
            $envelope = self::envelope($raw, true) ?? throw new \UnexpectedValueException(
                'The job is not a job envelope.',
            );
        } catch (\JsonException|\UnexpectedValueException $error) {
            // A job nobody can read never succeeds: park it, or recover() would feed it back to the worker for ever.
            $this->park($queue, ['raw' => $raw, 'error' => $error->getMessage()], 'Unreadable job.', [
                'error' => $error->getMessage(),
            ]);

            return;
        }

        // Before the container builds anything: a payload naming any other class must not get it constructed.
        if (!is_a($envelope['job'], JobInterface::class, allow_string: true)) {
            $error = "{$envelope['job']} is not a job: it does not implement " . JobInterface::class . '.';
            $this->park($queue, $envelope + ['error' => $error], 'Not a job.', [
                'job' => $envelope['job'],
                'id' => $envelope['id'],
            ]);

            return;
        }

        $error = $this->call($envelope);
        // The job may use this same client: what it left on the connection (an open MULTI, another database) must
        // not reach the writes below or the next job.
        Session::reset($this->redis);
        if ($error !== null) {
            $this->retryOrPark($queue, $envelope, $error);
        }
    }

    /**
     * @param Envelope $envelope
     *
     * @return Throwable|null what the job threw
     */
    private function call(array $envelope): ?Throwable
    {
        try {
            // @mago-expect analysis:mixed-assignment
            $handler = $this->container->get($envelope['job']);
            if (!$handler instanceof JobInterface) {
                throw new \LogicException(
                    "{$envelope['job']} resolved to " . get_debug_type($handler) . ', not a job.',
                );
            }

            $handler($envelope['payload']);
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }

    /**
     * @param Envelope $envelope
     */
    private function retryOrPark(string $queue, array $envelope, Throwable $error): void
    {
        ++$envelope['attempts'];
        $context = [
            'job' => $envelope['job'],
            'id' => $envelope['id'],
            'attempt' => $envelope['attempts'],
            'error' => $error->getMessage(),
        ];
        if ($envelope['attempts'] >= $this->retry->maxAttempts) {
            $this->park(
                $queue,
                $envelope + ['error' => $error::class . ': ' . $error->getMessage()],
                'Job failed for good.',
                $context,
            );

            return;
        }

        $this->logger->warning('Job failed, retrying.', $context);
        $this->enqueue($queue, $envelope, $this->retry->delayMs($envelope['attempts']));
    }

    /**
     * Moves a job to `failed`, where no worker takes it again, and logs why.
     *
     * @param array<string, mixed> $entry what `failed` keeps: the envelope, or the raw job, and the error
     * @param array<string, mixed> $context
     */
    private function park(string $queue, array $entry, string $message, array $context): void
    {
        $this->logger->error($message, $context);
        $this->fail($queue, $entry);
    }

    /**
     * Pushes onto `failed`, then drops what lies beyond its newest MAX_FAILED.
     *
     * @param array<string, mixed> $entry
     */
    private function fail(string $queue, array $entry): void
    {
        $failed = "{$this->prefix}{$queue}:failed";
        $this->redis->lpush($failed, [json_encode($entry, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
        $this->redis->ltrim($failed, 0, self::MAX_FAILED - 1);
    }

    /**
     * @return Envelope|null null when $raw is not a job envelope
     *
     * @throws JsonException when $raw is not JSON and $strict is set
     */
    private static function envelope(string $raw, bool $strict = false): ?array
    {
        try {
            // @mago-expect analysis:mixed-assignment
            $envelope = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            return $strict ? throw $error : null;
        }

        if (
            !is_array($envelope)
            || !is_string($envelope['id'] ?? null)
            || !is_string($envelope['job'] ?? null)
            || !is_array($envelope['payload'] ?? null)
            || !is_int($envelope['attempts'] ?? null)
            || $envelope['attempts'] < 0
            // The worker writes it back to retry or park it: a value JSON can't hold (1e400 decodes to INF) would
            // throw there, after the job ran, and again on every recover().
            || json_encode($envelope) === false
        ) {
            return null;
        }

        /** @var Envelope $envelope */
        return $envelope;
    }

    private static function nowMs(): int
    {
        return (int) (microtime(true) * 1_000);
    }

    /**
     * @param Envelope $envelope
     */
    private function enqueue(string $queue, array $envelope, int $delayMs): void
    {
        $json = json_encode($envelope, JSON_THROW_ON_ERROR);
        $delayMs > 0 ? $this->redis->zadd("{$this->prefix}{$queue}:delayed", [
                $json => self::nowMs() + $delayMs,
            ]) : $this->redis->lpush($this->prefix . $queue, [$json]);
    }

    /** Moves delayed jobs that are due to the queue. Atomic, so two workers never both get a job. */
    private function promote(string $queue): void
    {
        // One script, so a crash cannot fall between taking a job off `delayed` and queueing it.
        $this->redis->eval(<<<'LUA'
            for _, job in ipairs(redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, ARGV[2])) do
                redis.call('ZREM', KEYS[1], job)
                redis.call('LPUSH', KEYS[2], job)
            end
            LUA, 2, "{$this->prefix}{$queue}:delayed", $this->prefix . $queue, (string) self::nowMs(), (string) self::PROMOTE_BATCH);
    }
}
