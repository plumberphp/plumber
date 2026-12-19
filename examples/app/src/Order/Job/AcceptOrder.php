<?php

declare(strict_types=1);

namespace App\Order\Job;

use App\{Order\Contract\OrderRepositoryInterface as OrderRepository, Order\Enum\Marketplace, Order\Event\OrderAccepted};
use Plumber\Contract\JobInterface;
use Psr\EventDispatcher\EventDispatcherInterface as Events;

/**
 * Stage 3, queue `orders.accept`: the marketplace-independent part. Validate, reserve stock and confirm the order to
 * the marketplace's API here; then announce it and mark it accepted. Safe to run twice (at-least-once delivery).
 */
final readonly class AcceptOrder implements JobInterface
{
    public const string QUEUE = 'orders.accept';

    public function __construct(
        private OrderRepository $orders,
        private Events $events,
    ) {}

    // #region accept
    #[\Override]
    public function __invoke(array $payload): void
    {
        /** @var array{marketplace: string, externalId: string, total: float} $payload as IntakeOrder dispatches it */
        $marketplace = Marketplace::from($payload['marketplace']);
        $order = $this->orders->find($marketplace, $payload['externalId']);
        if ($order === null || $order->status->value === 'accepted') {
            return;
        }

        // Announce first: if this throws, the order is still received and the retry announces it again. Saving first
        // would turn that retry into a silent no-op.
        $this->events->dispatch(new OrderAccepted($payload['marketplace'], $payload['externalId'], $payload['total']));
        $this->orders->save($order->accepted());
    }

    // #endregion accept
}
