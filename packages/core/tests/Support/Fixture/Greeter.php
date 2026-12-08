<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture;

class Greeter
{
    public function greet(string $name): string
    {
        return "Hello, {$name}!";
    }
}
