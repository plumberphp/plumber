<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use JsonException;
use PhpAmqpLib\Message\AMQPMessage;
use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\Internal\Consume;
use Plumber\RabbitMq\Internal\Publisher;
use Plumber\ValueObject\RetryPolicy;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs jobs from a queue, one at a time. A job that throws is retried as $retry says (by default 3 runs in all, 1 s
 * then 2 s apart, see RetryPolicy), then parked in `<queue>.failed`; the worker keeps going. A job
 * the broker redelivers (the worker died mid-run: out of memory, a kill, a deploy) counts as one run that failed, and
 * is retried or parked the same way instead of being run again at once. Jobs come from the container on every run,
 * so they may take services as constructor arguments; a message naming a class that is not a JobInterface is parked
 * before the container builds anything. Retries and parked copies go to the queue the worker reads, never to the one
 * a message names.
 *
 * @phpstan-import-type Envelope from Publisher
 */
final readonly class Worker
{
    private Publisher $publisher;

    public function __construct(
        private Connection $connection,
        private ContainerInterface $container,
        private LoggerInterface $logger,
        private RetryPolicy $retry = new RetryPolicy(),
    ) {
        $this->publisher = new Publisher($connection);
    }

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
        $channel->queue_declare($queue, durable: true, auto_delete: false);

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
            $this->publisher->park([
                'queue' => $queue,
                'raw' => base64_encode($message->getBody()),
            ], 'Not a job envelope.');

            return;
        }

        // Retries and parked copies go back to the queue the message came from: a `queue` field naming another one
        // (or a reserved `amq.` name the broker refuses) must not steer them.
        $envelope['queue'] = $queue;

        // Before the container builds anything: a message naming any other class must not get it constructed.
        if (!is_a($envelope['job'], JobInterface::class, allow_string: true)) {
            $this->logger->error('Parked a message that is not a job.', [
                'job' => $envelope['job'],
                'id' => $envelope['id'],
            ]);
            $this->publisher->park(
                $envelope,
                "{$envelope['job']} is not a job: it does not implement " . JobInterface::class . '.',
            );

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
            if (!$handler instanceof JobInterface) {
                throw new \LogicException(
                    "{$envelope['job']} resolved to " . get_debug_type($handler) . ', not a job.',
                );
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
        if ($envelope['attempts'] >= $this->retry->maxAttempts) {
            $this->logger->error('Job failed for good.', $context);
            $this->publisher->park($envelope, $error::class . ': ' . $error->getMessage());

            return;
        }

        $this->logger->warning('Job failed, retrying.', $context);
        $this->publisher->publish($envelope, $this->retry->delayMs($envelope['attempts']));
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
            || $envelope['attempts'] < 0
            // The worker publishes it again to retry or park it: a value JSON can't hold (1e400 decodes to INF)
            // would throw there, after the job ran, and the broker would hand the message back for ever.
            || json_encode($envelope) === false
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
