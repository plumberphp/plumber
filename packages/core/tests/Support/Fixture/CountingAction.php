<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture;

/** Counts its calls in a property, which is only right while it is built once per request. */
final class CountingAction
{
    private int $calls = 0;

    /** @return array{calls: int} */
    public function __invoke(): array
    {
        return ['calls' => ++$this->calls];
    }
}
