<?php

declare(strict_types=1);

namespace App\Order\Intake;

use App\{Order\Contract\OrderIntakeInterface as OrderIntake, Order\Enum\Marketplace, Order\Job\IntakeOrder};
use Override;
use Plumber\RabbitMq\Jobs;

/** Stage 1 in production: put the raw payload on `orders.intake` (the broker has it before this returns). */
final readonly class QueuedOrderIntake implements OrderIntake
{
    public function __construct(
        private Jobs $jobs,
    ) {}

    // #region accept
    #[Override]
    public function accept(Marketplace $marketplace, array $raw): void
    {
        $this->jobs->dispatch(
            IntakeOrder::class,
            ['marketplace' => $marketplace->value, 'raw' => $raw],
            IntakeOrder::QUEUE,
        );
    }

    // #endregion accept
}
