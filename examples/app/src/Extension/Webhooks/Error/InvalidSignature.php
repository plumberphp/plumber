<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Error;

/**
 * An inbound webhook that this secret didn't sign, or signed too long ago.
 */
final readonly class InvalidSignature
{
    public function __construct(
        public string $reason,
    ) {}
}
