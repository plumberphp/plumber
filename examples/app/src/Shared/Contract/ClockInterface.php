<?php

declare(strict_types=1);

namespace App\Shared\Contract;

use DateTimeImmutable;

/**
 * The current time as a dependency, so time-dependent code can be given a fixed clock.
 */
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
