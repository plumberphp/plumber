<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

final readonly class MissingSetting
{
    public function __construct(
        public string $name,
    ) {}
}
