<?php

declare(strict_types=1);

namespace Plumber\Mcp\Tests\Fixtures;

final readonly class PoliteGreeter implements Greeter
{
    #[\Override]
    public function greet(string $name): string
    {
        return "Hello, {$name}.";
    }
}
