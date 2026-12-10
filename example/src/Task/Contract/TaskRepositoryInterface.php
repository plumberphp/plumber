<?php

declare(strict_types=1);

namespace App\Task\Contract;

use App\Task\Dto\TaskDraft;
use App\Task\Entity\Change;
use App\Task\Entity\Task;
use App\Task\Error\TaskConflict;
use DateTimeImmutable;
use NandorDudas\Result\Result;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;

interface TaskRepositoryInterface
{
    /**
     * The newest change's `seq` (0: none yet). A stream asking for more than this is ahead of the data.
     */
    public function head(): int;

    /**
     * Every task, newest first. Read the head BEFORE this: a change that lands in between is then in both the
     * list and the feed, and applying it twice is harmless because changes are idempotent by revision.
     *
     * @return list<Task>
     */
    public function all(): array;

    /**
     * @return Result<Task, RowNotFound>
     */
    public function find(string $id): Result;

    /**
     * Creates (`baseRev` 0) or updates (`baseRev` = the current revision) a task and records the change in the
     * same transaction.
     *
     * @return Result<Task, TaskConflict|LockNotAcquired>
     */
    public function save(TaskDraft $draft, DateTimeImmutable $now): Result;

    /**
     * Deleting a task that is gone is not an error: the end state is what the caller asked for.
     *
     * @return Result<null, LockNotAcquired>
     */
    public function remove(string $id): Result;

    /**
     * @return list<Change> in `seq` order
     */
    public function changesSince(int $seq, int $limit): array;
}
