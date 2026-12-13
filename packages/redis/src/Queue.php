<?php

declare(strict_types=1);

namespace Plumber\Redis;

use JsonException;
use Predis\ClientInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * A reliable job queue on Redis lists. A job is a handler class (an invokable the container builds, taking the
 * payload array) plus a JSON payload. Keys, for queue `q`:
 *
 * - `plumber:queue:q`: waiting jobs (push on the left, take from the right: first in, first out)
 * - `plumber:queue:q:processing`: the job being run. It leaves only when the handler finishes, so a crash loses
 *   nothing; call recover() once at start-up, with one worker per queue, to put such a job back.
 * - `plumber:queue:q:delayed`: a sorted set of jobs waiting for their time (delays and retry backoff)
 * - `plumber:queue:q:failed`: jobs that ran out of attempts, with the error
 *
 * Delivery is at least once: a job can run twice (a crash after the handler, before the removal), so handlers
 * must be idempotent. A failing job is retried with exponential backoff (`$backoffMs << (attempt - 1)`: 1 s, 2 s, 4 s, ...
 * by default; the shift stops at 20 and the delay at `$maxBackoffMs`), up to `$maxAttempts` runs, then moved to `failed`.
 *
 * @phpstan-type Envelope array{id: string, job: class-string, payload: array<array-key, mixed>, attempts: int}
 */
final readonly class Queue
{
    /** Most delayed jobs moved to the queue per promotion. */
    private const int PROMOTE_BATCH = 100;

    public function __construct(
        private ClientInterface $redis,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private int $maxAttempts = 3,
        private int $backoffMs = 1_000,
        private string $prefix = 'plumber:queue:',
        private int $maxBackoffMs = 3_600_000,
    ) {}

    /**
     * @param class-string $job invokable, called with $payload
     * @param array<array-key, mixed> $payload must be JSON-encodable
     *
     * @return string the job id
     *
     * @throws JsonException when the payload is not JSON-encodable.
     */
    public function push(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->enqueue($queue, ['id' => $id, 'job' => $job, 'payload' => $payload, 'attempts' => 0], $delayMs);

        return $id;
    }

    /** Puts a job a crashed worker left half-done back on the queue; returns how many. */
    public function recover(string $queue = 'default'): int
    {
        $recovered = 0;
        while (
            $this->redis->lmove("{$this->prefix}{$queue}:processing", $this->prefix . $queue, 'RIGHT', 'RIGHT') !== null
        ) {
            ++$recovered;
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
    public function work(string $queue = 'default', int $maxJobs = 0, float $idle = 0.0): int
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

            $this->run($queue, $raw);
            $this->redis->lrem($processing, 1, $raw);
            [$handled, $lastJob] = [$handled + 1, microtime(true)];
        }

        return $handled;
    }

    private function run(string $queue, string $raw): void
    {
        try {
            // @mago-expect analysis:mixed-assignment
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            is_array($decoded) || throw new \UnexpectedValueException('The job is not a JSON object.');
            /** @var Envelope $envelope */
            $envelope = $decoded;
        } catch (\JsonException|\UnexpectedValueException $error) {
            // A job nobody can read never succeeds: park it, or recover() would feed it back to the worker for ever.
            $this->logger->error('Unreadable job.', ['error' => $error->getMessage()]);
            $this->redis->lpush("{$this->prefix}{$queue}:failed", [
                json_encode([
                    'raw' => $raw,
                    'error' => $error->getMessage(),
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);

            return;
        }

        try {
            // @mago-expect analysis:mixed-assignment
            $handler = $this->container->get($envelope['job']);
            if (!is_callable($handler)) {
                throw new \LogicException("{$envelope['job']} is not invokable.");
            }

            $handler($envelope['payload']);
        } catch (Throwable $error) {
            ++$envelope['attempts'];
            $context = [
                'job' => $envelope['job'],
                'id' => $envelope['id'],
                'attempt' => $envelope['attempts'],
                'error' => $error->getMessage(),
            ];
            if ($envelope['attempts'] >= $this->maxAttempts) {
                $this->logger->error('Job failed for good.', $context);
                $this->redis->lpush("{$this->prefix}{$queue}:failed", [
                    json_encode(
                        $envelope + ['error' => $error::class . ': ' . $error->getMessage()],
                        JSON_THROW_ON_ERROR,
                    ),
                ]);

                return;
            }

            $this->logger->warning('Job failed, retrying.', $context);
            $this->enqueue($queue, $envelope, min($this->backoffMs * (1 << min($envelope['attempts'] - 1, 20)), $this->maxBackoffMs));
        }
    }

    private static function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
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
