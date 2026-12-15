<?php

declare(strict_types=1);

namespace Marketplace\Order\Error;

final readonly class InvalidOrder
{
    /**
     * @param array<string, string> $errors field => what it must be
     */
    public function __construct(
        public array $errors,
    ) {}
}
