<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Error;

/**
 * The receiver was unreachable or answered with something other than 2xx.
 */
final readonly class DeliveryFailed
{
    public function __construct(
        public string $reason,
    ) {}
}
