<?php

declare(strict_types=1);

namespace Plumber\Mcp\Tests\Fixtures;

interface Greeter
{
    public function greet(string $name): string;
}
