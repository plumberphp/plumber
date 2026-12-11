<?php

declare(strict_types=1);

namespace App\Task\Entity;

use JsonSerializable;

/**
 * `rev` counts the writes of this task (1 on creation). A client sends the revision it saw, so a write based on
 * stale data is refused instead of silently overwriting someone else's.
 */
final readonly class Task implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $title,
        public bool $done,
        public int $rev,
        public string $createdAt,
    ) {}

    /**
     * @return array{id: string, title: string, done: bool, rev: int, createdAt: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'done' => $this->done,
            'rev' => $this->rev,
            'createdAt' => $this->createdAt,
        ];
    }
}
