<?php

declare(strict_types=1);

namespace App\Stock\Error;

final readonly class OrderNotFound
{
    public function __construct(
        public int $orderId,
    ) {}
}
