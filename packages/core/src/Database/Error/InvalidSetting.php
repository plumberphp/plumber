<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

/**
 * A setting is present but unusable. $reason never quotes the value: it may be a secret.
 */
final readonly class InvalidSetting
{
    public function __construct(
        public string $name,
        public string $reason,
    ) {}
}
