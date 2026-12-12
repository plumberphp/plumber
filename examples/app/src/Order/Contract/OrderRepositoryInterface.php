<?php

declare(strict_types=1);

namespace App\Order\Contract;

use App\Order\Entity\Order;
use App\Order\Enum\Marketplace;

interface OrderRepositoryInterface
{
    /** Stores a new order. False when that marketplace order is already there: its webhook was sent twice. */
    public function receive(Order $order): bool;

    public function save(Order $order): void;

    public function find(Marketplace $marketplace, string $externalId): ?Order;
}
