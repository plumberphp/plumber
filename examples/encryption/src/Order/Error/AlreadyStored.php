<?php

declare(strict_types=1);

namespace Marketplace\Order\Error;

/** The marketplace sent this order before (a retried webhook): $id is the stored one. */
final readonly class AlreadyStored
{
    public function __construct(
        public int $id,
    ) {}
}
