<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

final readonly class MissingSetting
{
    public function __construct(
        public string $name,
    ) {}
}
