<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\EventPublisher;

/** Stage 3, queue orders.accept: the checks and the confirmation back to the marketplace go here; then announce it. */
final readonly class AcceptOrder implements JobInterface
{
    public function __construct(
        private OrderStore $orders,
        private EventPublisher $events,
    ) {}

    /** @param array{marketplace: string, externalId: string, total: float} $payload */
    public function __invoke(array $payload): void
    {
        $this->orders->accepted[] = "{$payload['marketplace']}:{$payload['externalId']}";
        ($this->events)(new OrderAccepted($payload['marketplace'], $payload['externalId'], $payload['total']));
    }
}
