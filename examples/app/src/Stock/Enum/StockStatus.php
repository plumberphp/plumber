<?php

declare(strict_types=1);

namespace App\Stock\Enum;

/**
 * Where an order is in its reservation: pending, then reserved, then paid, or reserved, then released. Each step
 * starts only from the status before it.
 */
enum StockStatus: string
{
    case Pending = 'pending';
    case Reserved = 'reserved';
    case Paid = 'paid';
    case Released = 'released';
}
