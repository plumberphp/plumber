<?php

declare(strict_types=1);

namespace App\Order\Intake;

use App\Order\Contract\OrderIntakeInterface;
use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Entity\Order;
use App\Order\Enum\Marketplace;
use App\Order\Enum\OrderStatus;
use App\Order\Event\OrderAccepted;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface as Events;

/** Without RabbitMQ (no RABBITMQ_URL): both stages run inside the request. Same result, none of the isolation. */
final readonly class InlineOrderIntake implements OrderIntakeInterface
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private Events $events,
    ) {}

    #[Override]
    public function accept(Marketplace $marketplace, array $raw): void
    {
        $data = $marketplace->normalize($raw);
        $order = new Order($marketplace, $data['externalId'], $data['total']);
        if (
            !$this->orders->receive($order)
            && $this->orders->find($marketplace, $data['externalId'])?->status !== OrderStatus::Received
        ) {
            return;
        }

        // Announce before saving: a failure leaves the order received, and the webhook's retry finishes it.
        $this->events->dispatch(new OrderAccepted($marketplace->value, $data['externalId'], $data['total']));
        $this->orders->save($order->accepted());
    }
}
