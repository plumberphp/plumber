<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

final readonly class OrderAccepted
{
    public function __construct(
        public string $marketplace,
        public string $externalId,
        public float $total,
    ) {}
}
