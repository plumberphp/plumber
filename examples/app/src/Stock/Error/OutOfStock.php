<?php

declare(strict_types=1);

namespace App\Stock\Error;

/**
 * A line asks for more than is in stock; $available is what the transaction saw.
 */
final readonly class OutOfStock
{
    public function __construct(
        public int $productId,
        public int $requested,
        public int $available,
    ) {}
}
