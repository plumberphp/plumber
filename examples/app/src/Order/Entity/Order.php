<?php

declare(strict_types=1);

namespace App\Order\Entity;

use App\Order\Enum\Marketplace;
use App\Order\Enum\OrderStatus;

final readonly class Order
{
    public function __construct(
        public Marketplace $marketplace,
        public string $externalId,
        public float $total,
        public OrderStatus $status = OrderStatus::Received,
    ) {}

    public function accepted(): self
    {
        return new self($this->marketplace, $this->externalId, $this->total, OrderStatus::Accepted);
    }
}
