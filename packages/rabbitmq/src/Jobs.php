<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Symfony\Component\Uid\Uuid;

/**
 * Puts jobs on durable queues. A job is a handler class (an invokable the container builds, taking the payload
 * array) plus a JSON payload; the message is persistent, so it survives a broker restart.
 *
 * A delayed job waits in `<queue>.delay.<ms>` (a delay rounds up to 100 ms below a second, to the whole second above), a queue whose messages all expire after the same time and are
 * dead-lettered back to `<queue>`: a per-queue TTL, so a long delay never blocks a short one behind it.
 *
 * @phpstan-type Envelope array{id: string, job: class-string, payload: array<array-key, mixed>, queue: string, attempts: int}
 */
final readonly class Jobs
{
    /** A delay queue outlives its TTL by this long before RabbitMQ drops it unused. */
    private const int DELAY_QUEUE_GRACE_MS = 60_000;

    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * @param class-string $job invokable, called with $payload
     * @param array<array-key, mixed> $payload must be JSON-encodable
     *
     * @return string the job id
     *
     * @throws JsonException when the payload is not JSON-encodable.
     */
    public function dispatch(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->publish([
            'id' => $id,
            'job' => $job,
            'payload' => $payload,
            'queue' => $queue,
            'attempts' => 0,
        ], $delayMs);

        return $id;
    }

    /**
     * @param Envelope $envelope
     */
    public function publish(array $envelope, int $delayMs = 0): void
    {
        $queue = $envelope['queue'];
        $delayMs = self::bucket($delayMs);

        $this->connection->run(static function (AMQPChannel $channel) use ($envelope, $queue, $delayMs): void {
            $channel->queue_declare($queue, false, true, false, false);
            $target = $queue;

            if ($delayMs > 0) {
                $target = "{$queue}.delay.{$delayMs}";
                $channel->queue_declare($target, false, true, false, false, false, new AMQPTable([
                    'x-message-ttl' => $delayMs,
                    'x-dead-letter-exchange' => '',
                    'x-dead-letter-routing-key' => $queue,
                    'x-expires' => ($delayMs * 2) + 60_000,
                ]));
            }

            $channel->basic_publish(self::message($envelope), '', $target);
            $channel->wait_for_pending_acks();
        });
    }

    /**
     * Parks a job for good, with the reason, in `<queue>.failed`: inspect it and dispatch it again by hand.
     *
     * @param array{queue: string}&array<string, mixed> $envelope an Envelope, or the raw body of a message that is not one
     */
    public function fail(array $envelope, string $error): void
    {
        $failed = "{$envelope['queue']}.failed";

        $this->connection->run(static function (AMQPChannel $channel) use ($envelope, $error, $failed): void {
            $channel->queue_declare($failed, false, true, false, false);
            $channel->basic_publish(self::message(['error' => $error] + $envelope), '', $failed);
            $channel->wait_for_pending_acks();
        });
    }

    /**
     * Every distinct delay is a queue of its own, so a caller computing delays (one per timestamp) would create
     * queues without end: a delay rounds up to 100 ms below a second and to the whole second from there, which
     * bounds them. Zero or less is no delay.
     */
    private static function bucket(int $delayMs): int
    {
        return match (true) {
            $delayMs <= 0 => 0,
            $delayMs < 1_000 => (int) (ceil($delayMs / 100) * 100),
            default => (int) (ceil($delayMs / 1_000) * 1_000),
        };
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function message(array $body): AMQPMessage
    {
        return new AMQPMessage(json_encode($body, JSON_THROW_ON_ERROR), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ]);
    }
}
