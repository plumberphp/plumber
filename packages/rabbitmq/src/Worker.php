<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use JsonException;
use PhpAmqpLib\Message\AMQPMessage;
use Plumber\RabbitMq\Internal\Consume;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs jobs from a queue, one at a time. A job that throws is retried with exponential backoff
 * (`$backoffMs << (attempt - 1)`: 1 s, 2 s, 4 s, ... by default) up to `$maxAttempts` runs in total, then parked in `<queue>.failed`; the worker keeps
 * going. A job the broker redelivers (the worker died mid-run: out of memory, a kill, a deploy) counts as one run
 * that failed, and is retried or parked the same way instead of being run again at once. Handlers come from the
 * container on every job, so they may take services as constructor arguments.
 *
 * @phpstan-import-type Envelope from Jobs
 */
final readonly class Worker
{
    public function __construct(
        private Connection $connection,
        private Jobs $jobs,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private int $maxAttempts = 3,
        private int $backoffMs = 1_000,
    ) {}

    /**
     * Blocks, handling jobs of $queue.
     *
     * @param int $maxJobs stop after this many (0: never): restart the process now and then to bound memory
     * @param float $idle stop after this many seconds without a job (0: wait for ever)
     *
     * @return int jobs taken off the queue, failed ones included
     */
    public function run(string $queue = 'default', int $maxJobs = 0, float $idle = 0.0): int
    {
        $channel = $this->connection->channel();
        $channel->queue_declare($queue, false, true, false, false);

        return Consume::loop(
            $channel,
            $queue,
            function (AMQPMessage $message) use ($queue): void {
                $this->handle($message, $queue);
            },
            $maxJobs,
            $idle,
            // what reaches the loop is the broker's failure (a retry that could not be published): keep the job.
            requeue: true,
        );
    }

    private function handle(AMQPMessage $message, string $queue): void
    {
        $envelope = self::envelope($message);
        if ($envelope === null) {
            $this->logger->error('Parked an unreadable job message.', ['queue' => $queue]);
            $this->jobs->fail(['queue' => $queue, 'raw' => base64_encode($message->getBody())], 'Not a job envelope.');

            return;
        }

        // The broker hands a message back only when its consumer never acknowledged it: the last run died (out of
        // memory, exit(), a kill) without reaching a catch. Count that run, or a poison job would crash the worker for ever.
        if ($message->isRedelivered()) {
            $this->failed($envelope, new \RuntimeException('Redelivered: the worker died while running it.'));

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
            $this->failed($envelope, $error);
        }
    }

    /**
     * @param Envelope $envelope
     */
    private function failed(array $envelope, Throwable $error): void
    {
        ++$envelope['attempts'];
        $context = [
            'job' => $envelope['job'],
            'id' => $envelope['id'],
            'attempt' => $envelope['attempts'],
            'error' => $error->getMessage(),
        ];
        if ($envelope['attempts'] >= $this->maxAttempts) {
            $this->logger->error('Job failed for good.', $context);
            $this->jobs->fail($envelope, $error::class . ': ' . $error->getMessage());

            return;
        }

        $this->logger->warning('Job failed, retrying.', $context);
        $this->jobs->publish($envelope, $this->backoffMs << min($envelope['attempts'] - 1, 20));
    }

    /**
     * @return Envelope|null null when the body is not a job envelope
     */
    private static function envelope(AMQPMessage $message): ?array
    {
        try {
            // @mago-expect analysis:mixed-assignment
            $envelope = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (
            !is_array($envelope)
            || !is_string($envelope['id'] ?? null)
            || !is_string($envelope['job'] ?? null)
            || !is_string($envelope['queue'] ?? null)
            || !is_array($envelope['payload'] ?? null)
            || !is_int($envelope['attempts'] ?? null)
        ) {
            return null;
        }

        // A parked job moved back by hand starts afresh: no stale error, a full set of attempts.
        if (array_key_exists('error', $envelope)) {
            unset($envelope['error']);
            $envelope['attempts'] = 0;
        }

        /** @var Envelope $envelope */
        return $envelope;
    }
}
