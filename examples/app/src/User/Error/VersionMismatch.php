<?php

declare(strict_types=1);

namespace App\User\Error;

/**
 * The client changed a user from a version that is no longer the stored one: someone else wrote first.
 */
final readonly class VersionMismatch
{
    public function __construct(
        public int $id,
        public int $current,
    ) {}
}
