<?php

declare(strict_types=1);

namespace App\Order\Event;

/** Published to RabbitMQ's `plumber.events` exchange: the warehouse, invoicing and the rest bind their own queues. */
final readonly class OrderAccepted
{
    public function __construct(
        public string $marketplace,
        public string $externalId,
        public float $total,
    ) {}
}
