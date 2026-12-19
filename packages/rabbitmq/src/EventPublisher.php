<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use JsonSerializable;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * A PSR-14 listener that publishes the event to the durable topic exchange `plumber.events`, so other services
 * (or this one, in another process) can react: `$events->listen(UserRegistered::class, EventPublisher::class)`.
 * The routing key is the class name with dots (`App.User.UserRegistered`); the body is `{"event", "data"}`, where
 * data is jsonSerialize() or the public properties.
 */
final readonly class EventPublisher
{
    public const string EXCHANGE = 'plumber.events';

    public function __construct(
        private Connection $connection,
    ) {}

    public function __invoke(object $event): void
    {
        // @mago-expect analysis:mixed-assignment
        $data = $event instanceof JsonSerializable ? $event->jsonSerialize() : get_object_vars($event);
        $message = new AMQPMessage(json_encode(['event' => $event::class, 'data' => $data], JSON_THROW_ON_ERROR), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ]);

        $this->connection->run(static function (AMQPChannel $channel) use ($event, $message): void {
            $channel->exchange_declare(self::EXCHANGE, AMQPExchangeType::TOPIC, durable: true, auto_delete: false);
            $channel->basic_publish($message, self::EXCHANGE, str_replace('\\', '.', $event::class));
            $channel->wait_for_pending_acks();
        });
    }
}
