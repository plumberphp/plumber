<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Http;

// Not a controller by name, no methods besides __invoke: skipped.
final class Health
{
    public function __invoke(): string
    {
        return Health::class;
    }
}
