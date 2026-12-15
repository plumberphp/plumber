<?php

declare(strict_types=1);

namespace Marketplace\Order\Error;

final readonly class OrderNotFound
{
    public function __construct(
        public int $id,
    ) {}
}
