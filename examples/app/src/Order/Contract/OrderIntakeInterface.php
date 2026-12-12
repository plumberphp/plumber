<?php

declare(strict_types=1);

namespace App\Order\Contract;

use App\Order\Enum\Marketplace;

/**
 * What the webhook controller calls: take an order payload off the request path. A queue implements it for
 * production (QueuedOrderIntake); InlineOrderIntake runs it at once for a quick try and the tests.
 */
interface OrderIntakeInterface
{
    /**
     * @param array<string, mixed> $raw the marketplace's payload, as received
     */
    public function accept(Marketplace $marketplace, array $raw): void;
}
