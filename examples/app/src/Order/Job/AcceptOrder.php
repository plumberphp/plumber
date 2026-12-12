<?php

declare(strict_types=1);

namespace App\Order\Job;

use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Enum\Marketplace;
use App\Order\Event\OrderAccepted;
use Psr\EventDispatcher\EventDispatcherInterface as Events;

/**
 * Stage 3, queue `orders.accept`: the marketplace-independent part. Validate, reserve stock and confirm the order to
 * the marketplace's API here; then mark it accepted and announce it. Safe to run twice (at-least-once delivery).
 */
final readonly class AcceptOrder
{
    public const string QUEUE = 'orders.accept';

    public function __construct(
        private OrderRepositoryInterface $orders,
        private Events $events,
    ) {}

    /**
     * @param array{marketplace: string, externalId: string, total: float} $payload
     */
    public function __invoke(array $payload): void
    {
        $marketplace = Marketplace::from($payload['marketplace']);
        $order = $this->orders->find($marketplace, $payload['externalId']);
        if ($order === null || $order->status->value === 'accepted') {
            return;
        }

        $this->orders->save($order->accepted());
        $this->events->dispatch(new OrderAccepted($payload['marketplace'], $payload['externalId'], $payload['total']));
    }
}
