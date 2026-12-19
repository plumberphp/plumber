<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Store;

use App\Extension\Webhooks\Contract\SeenSetInterface as SeenSet;

/**
 * One worker's ids, for tests and USER_STORAGE=memory: with more workers, each one would handle a retry once.
 */
final class InMemorySeenSet implements SeenSet
{
    /** @var array<string, int> id => when it was seen, oldest first */
    private array $seen = [];

    #[\Override]
    public function add(string $id, int $now): bool
    {
        foreach ($this->seen as $old => $seenAt) {
            if ($seenAt > ($now - self::KEEP_SECONDS)) {
                break; // the rest is newer
            }

            unset($this->seen[$old]);
        }

        if (array_key_exists($id, $this->seen)) {
            return false;
        }

        $this->seen[$id] = $now;

        return true;
    }

    #[\Override]
    public function forget(string $id): void
    {
        unset($this->seen[$id]);
    }
}
