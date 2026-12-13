<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Internal;

use Closure;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

/**
 * The consume loop shared by the job worker and the event subscriber: one message in flight (prefetch 1),
 * acknowledged after the callback returns. A callback that throws rejects the message and rethrows, so a defect
 * stops the worker. $requeue puts the message back (for failures that are the broker's, not the message's);
 * without it a poison message is dropped instead of spinning the worker.
 *
 * @internal
 */
final class Consume
{
    /**
     * @param Closure(AMQPMessage): void $callback
     * @param int $max stop after this many messages; 0 is no limit
     * @param float $idle stop when nothing arrives for this many seconds; 0 waits for ever
     *
     * @return int messages handled
     */
    public static function loop(
        AMQPChannel $channel,
        string $queue,
        Closure $callback,
        int $max,
        float $idle,
        bool $requeue = false,
    ): int {
        $handled = 0;
        $lost = false;
        $channel->basic_qos(0, 1, false);
        $tag = $channel->basic_consume(
            $queue,
            '',
            false,
            false,
            false,
            false,
            static function (AMQPMessage $message) use ($callback, $channel, &$handled, &$lost, $requeue): void {
                try {
                    $callback($message);
                } catch (Throwable $error) {
                    // A reconnect inside the callback closed this channel: its unacknowledged message is the broker's.
                    if ($channel->is_open()) {
                        $message->nack($requeue);
                    }

                    throw $error;
                }

                if (!$channel->is_open()) {
                    $lost = true; // the channel was replaced under us: the broker redelivers; stop, don't ack

                    return;
                }

                $message->ack();
                ++$handled;
            },
        );

        try {
            while (!$lost && $channel->is_consuming() && ($max === 0 || $handled < $max)) {
                try {
                    $channel->wait(null, false, $idle > 0 ? $idle : 0);
                } catch (AMQPTimeoutException) {
                    break;
                }
            }
        } finally {
            if ($channel->is_open()) {
                $channel->basic_cancel($tag);
            }
        }

        return $handled;
    }
}
