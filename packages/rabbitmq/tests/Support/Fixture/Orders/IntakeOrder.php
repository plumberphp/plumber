<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Support\Fixture\Orders;

use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\Jobs;

/** Stage 2, queue orders.intake: normalize the marketplace's payload, store it once, hand it to acceptance. */
final readonly class IntakeOrder implements JobInterface
{
    public function __construct(
        private OrderStore $orders,
        private Jobs $jobs,
    ) {}

    /** @param array{marketplace: string, raw: array<string, mixed>} $payload */
    public function __invoke(array $payload): void
    {
        $marketplace = Marketplace::from($payload['marketplace']);
        $order = $marketplace->normalize($payload['raw']);
        if (!$this->orders->receive($marketplace, $order)) {
            return; // the marketplace re-sent the webhook: already have it
        }

        $this->jobs->dispatch(AcceptOrder::class, ['marketplace' => $marketplace->value] + $order, 'orders.accept');
    }
}
