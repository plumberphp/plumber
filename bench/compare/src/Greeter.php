<?php

declare(strict_types=1);

namespace Bench;

/** The one service every framework's controller gets injected, so DI has something to resolve. */
final class Greeter
{
    public function greet(string $who): string
    {
        return "Hello, {$who}!";
    }
}
