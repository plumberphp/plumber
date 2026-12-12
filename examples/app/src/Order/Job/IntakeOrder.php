<?php

declare(strict_types=1);

namespace App\Order\Job;

use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Entity\Order;
use App\Order\Enum\Marketplace;
use Plumber\RabbitMq\Jobs;

/**
 * Stage 2, queue `orders.intake`: normalize the marketplace's payload, store the order once (a retried webhook is a
 * no-op), then hand it to acceptance. A payload that cannot be normalized throws: the worker retries it, then parks
 * it in `orders.intake.failed`, and the orders behind it flow on.
 */
final readonly class IntakeOrder
{
    public const string QUEUE = 'orders.intake';

    public function __construct(
        private OrderRepositoryInterface $orders,
        private Jobs $jobs,
    ) {}

    /**
     * @param array{marketplace: string, raw: array<string, mixed>} $payload
     */
    public function __invoke(array $payload): void
    {
        $marketplace = Marketplace::from($payload['marketplace']);
        $data = $marketplace->normalize($payload['raw']);

        if (!$this->orders->receive(new Order($marketplace, $data['externalId'], $data['total']))) {
            return;
        }

        $this->jobs->dispatch(AcceptOrder::class, ['marketplace' => $marketplace->value] + $data, AcceptOrder::QUEUE);
    }
}
