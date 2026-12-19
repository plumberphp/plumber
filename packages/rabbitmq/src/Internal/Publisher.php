<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Internal;

use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Plumber\RabbitMq\Connection;

/**
 * Publishes job envelopes, delayed or not, and parks the ones that are done for: what Jobs, Worker and Subscriber
 * share. Every message is persistent, so it survives a broker restart.
 *
 * A delayed job waits in `<queue>.delay.<ms>` (a delay rounds up to 100 ms below a second, to the whole second
 * above), a queue whose messages all expire after the same time and are dead-lettered back to `<queue>`: a
 * per-queue TTL, so a long delay never blocks a short one behind it.
 *
 * @phpstan-type Envelope array{id: string, job: class-string, payload: array<array-key, mixed>, queue: string, attempts: int}
 *
 * @internal
 */
final readonly class Publisher
{
    /** A delay queue outlives its TTL by this long before RabbitMQ drops it unused. */
    private const int DELAY_QUEUE_GRACE_MS = 60_000;

    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * @param Envelope $envelope
     *
     * @throws JsonException when the payload is not JSON-encodable.
     */
    public function publish(array $envelope, int $delayMs = 0): void
    {
        $queue = $envelope['queue'];
        $delayMs = self::bucket($delayMs);

        $this->connection->run(static function (AMQPChannel $channel) use ($envelope, $queue, $delayMs): void {
            $channel->queue_declare($queue, durable: true, auto_delete: false);
            $target = $queue;

            if ($delayMs > 0) {
                $target = "{$queue}.delay.{$delayMs}";
                $channel->queue_declare($target, durable: true, auto_delete: false, arguments: new AMQPTable([
                    'x-message-ttl' => $delayMs,
                    'x-dead-letter-exchange' => '',
                    'x-dead-letter-routing-key' => $queue,
                    'x-expires' => ($delayMs * 2) + self::DELAY_QUEUE_GRACE_MS,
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
    public function park(array $envelope, string $error): void
    {
        $failed = "{$envelope['queue']}.failed";

        $this->connection->run(static function (AMQPChannel $channel) use ($envelope, $error, $failed): void {
            $channel->queue_declare($failed, durable: true, auto_delete: false);
            // The error is any exception's message, cut mid-character as often as not: a park that threw would
            // hand the message back to the head of the queue, and the worker would die on it at every start.
            $channel->basic_publish(
                self::message(['error' => $error] + $envelope, JSON_INVALID_UTF8_SUBSTITUTE),
                '',
                $failed,
            );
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
     * @param int $flags json_encode() flags on top of JSON_THROW_ON_ERROR
     */
    private static function message(array $body, int $flags = 0): AMQPMessage
    {
        return new AMQPMessage(json_encode($body, JSON_THROW_ON_ERROR | $flags), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ]);
    }
}
