<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use Closure;
use PhpAmqpLib\Message\AMQPMessage;
use Plumber\RabbitMq\Internal\Consume;

/**
 * The other end of EventPublisher: a durable queue of your own, bound to `plumber.events` by a routing key
 * pattern (`App.User.*`, `#` for all), and a loop handing each event to a callback.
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
     * @param int $max stop after this many events (0: never)
     * @param float $idle stop after this many seconds without one (0: wait for ever)
     *
     * @return int events handled
     */
    public function listen(string $queue, string $bindingKey, Closure $handler, int $max = 0, float $idle = 0.0): int
    {
        $channel = $this->connection->channel();
        $channel->exchange_declare(EventPublisher::EXCHANGE, 'topic', false, true, false);
        $channel->queue_declare($queue, false, true, false, false);
        $channel->queue_bind($queue, EventPublisher::EXCHANGE, $bindingKey);

        return Consume::loop(
            $channel,
            $queue,
            static function (AMQPMessage $message) use ($handler): void {
                /** @var array{event: string, data: array<array-key, mixed>} $body */
                $body = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $handler($body['event'], $body['data']);
            },
            $max,
            $idle,
        );
    }
}
