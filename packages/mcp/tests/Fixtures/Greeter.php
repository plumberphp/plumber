<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Mcp\Tests\Fixtures;

interface Greeter
{
    public function greet(string $name): string;
}
