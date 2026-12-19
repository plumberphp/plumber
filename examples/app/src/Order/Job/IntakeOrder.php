<?php

declare(strict_types=1);

namespace App\Order\Job;

use App\{
    Order\Contract\OrderRepositoryInterface as OrderRepository,
    Order\Entity\Order,
    Order\Enum\Marketplace,
    Order\Enum\OrderStatus
};
use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\Jobs;

/**
 * Stage 2, queue `orders.intake`: normalize the marketplace's payload, store the order once (a retried webhook is a
 * no-op unless the first run never reached acceptance), then hand it to acceptance. A payload that cannot be normalized throws: the worker retries it, then parks
 * it in `orders.intake.failed`, and the orders behind it flow on.
 */
final readonly class IntakeOrder implements JobInterface
{
    public const string QUEUE = 'orders.intake';

    public function __construct(
        private OrderRepository $orders,
        private Jobs $jobs,
    ) {}

    // #region intake
    #[\Override]
    public function __invoke(array $payload): void
    {
        /** @var array{marketplace: string, raw: array<string, mixed>} $payload as QueuedOrderIntake dispatches it */
        $marketplace = Marketplace::from($payload['marketplace']);
        $data = $marketplace->normalize($payload['raw']);

        // Already stored and still only received: an earlier run died before dispatching, so dispatch now.
        // AcceptOrder is idempotent, so a duplicate dispatch is harmless; a lost one is not.
        if (
            !$this->orders->receive(new Order($marketplace, $data['externalId'], $data['total']))
            && $this->orders->find($marketplace, $data['externalId'])?->status !== OrderStatus::Received
        ) {
            return;
        }

        $this->jobs->dispatch(AcceptOrder::class, ['marketplace' => $marketplace->value] + $data, AcceptOrder::QUEUE);
    }

    // #endregion intake
}
