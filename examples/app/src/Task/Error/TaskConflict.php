<?php

declare(strict_types=1);

namespace App\Task\Error;

/**
 * The write was based on a revision that is no longer the current one (or created a task that exists).
 */
final readonly class TaskConflict
{
    public function __construct(
        public string $id,
    ) {}
}
