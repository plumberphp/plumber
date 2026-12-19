<?php

declare(strict_types=1);

namespace App\Stock\Error;

use App\Stock\Enum\StockStatus;

/**
 * The order isn't in the status this step starts from; $status is the one it is in.
 */
final readonly class WrongStatus
{
    public function __construct(
        public int $orderId,
        public StockStatus $status,
    ) {}
}
