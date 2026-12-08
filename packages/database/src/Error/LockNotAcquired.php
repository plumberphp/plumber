<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

/**
 * Another connection held the named lock for the whole timeout.
 */
final readonly class LockNotAcquired
{
    public function __construct(
        public string $name,
        public int $timeout,
    ) {}
}
