<?php

declare(strict_types=1);

namespace App\Stock\Error;

/**
 * Another request is changing this order right now: try again in a moment.
 */
final readonly class OrderBusy
{
    public function __construct(
        public int $orderId,
    ) {}
}
