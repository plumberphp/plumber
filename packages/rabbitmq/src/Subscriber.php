<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use Closure;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use Plumber\RabbitMq\Internal\Consume;
use Plumber\RabbitMq\Internal\Publisher;
use Throwable;

/**
 * The other end of EventPublisher: a durable queue of your own, bound to `plumber.events` by a routing key
 * pattern (`App.User.*`, `#` for all), and a loop handing each event to a callback. An event that cannot be decoded,
 * or whose callback throws, is parked in `<queue>.failed` and the loop goes on.
 */
final readonly class Subscriber
{
    public function __construct(
        private Connection $connection,
    ) {}

    /**
     * Blocks, calling $handler(event class, data) for every matching event.
     *
     * @param Closure(string, array<array-key, mixed>): void $handler
     * @param string $bindingKey routing key pattern: `*` is one word, `#` any number
     * @param int $maxEvents stop after this many events (0: never)
     * @param float $idle stop after this many seconds without one (0: wait for ever)
     *
     * @return int events handled
     */
    public function run(string $queue, string $bindingKey, Closure $handler, int $maxEvents = 0, float $idle = 0.0): int
    {
        $channel = $this->connection->channel();
        $channel->exchange_declare(
            EventPublisher::EXCHANGE,
            AMQPExchangeType::TOPIC,
            durable: true,
            auto_delete: false,
        );
        $channel->queue_declare($queue, durable: true, auto_delete: false);
        $channel->queue_bind($queue, EventPublisher::EXCHANGE, $bindingKey);

        return Consume::loop(
            $channel,
            $queue,
            function (AMQPMessage $message) use ($handler, $queue): void {
                try {
                    /** @var array{event: string, data: array<array-key, mixed>} $body */
                    $body = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $handler($body['event'], $body['data']);
                } catch (Throwable $error) {
                    // One bad event must not stop the subscriber or vanish: park it, as the worker parks a job.
                    new Publisher($this->connection)->park(
                        ['queue' => $queue, 'raw' => base64_encode($message->getBody())],
                        $error::class . ': ' . $error->getMessage(),
                    );
                }
            },
            $maxEvents,
            $idle,
            // what reaches the loop is the broker's failure (the event could not be parked): keep the event.
            requeue: true,
        );
    }
}
