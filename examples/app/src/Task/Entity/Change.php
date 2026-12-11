<?php

declare(strict_types=1);

namespace App\Task\Entity;

use App\Task\Enum\ChangeKind;
use JsonSerializable;

/**
 * One entry of the change feed. An upsert carries the task as it was written; a delete only its id and the
 * revision the deletion has, so a late, older upsert can be told apart from it.
 */
final readonly class Change implements JsonSerializable
{
    public function __construct(
        public int $seq,
        public ChangeKind $kind,
        public string $taskId,
        public int $rev,
        public ?Task $task,
    ) {}

    /**
     * @return array{seq: int, kind: string, id: string, rev: int, task: ?Task}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'seq' => $this->seq,
            'kind' => $this->kind->value,
            'id' => $this->taskId,
            'rev' => $this->rev,
            'task' => $this->task,
        ];
    }
}
