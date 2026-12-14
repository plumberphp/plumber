<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use PDO;

/**
 * Prepared statements kept for reuse on one connection: a server-side prepare is a round trip of its own (pdo_pgsql
 * also deallocates it in another), which a repeated query then skips.
 *
 * Bounded by count and by SQL length, and keyed by the SQL text alone: nothing of a request is kept. Dropped when the
 * connection changes, and when it sat unused for a while: a long-idle connection is the one a server or a firewall may
 * have closed, and a statement run on it fails where a new prepare would have reconnected.
 *
 * @internal used by Database
 */
final class Statements
{
    private const int CAPACITY = 32;

    private const int MAX_SQL_BYTES = 4_096;

    private const int IDLE_NANOSECONDS = 5_000_000_000;

    /** @var array<string, Prepared> least recently used first */
    private array $entries = [];

    private ?PDO $pdo = null;

    private int $lastUsed = 0;

    /**
     * The idle statement for $sql, now busy, if it was last executed with the same parameter keys. Not one that
     * returns rows inside a transaction ($transacting): if a migration outdated its plan, PostgreSQL refuses it and
     * aborts the transaction, which a new prepare would not have done.
     *
     * @param list<int|string> $shape
     */
    public function take(PDO $pdo, string $sql, array $shape, bool $transacting): ?Prepared
    {
        $now = (int) hrtime(true);
        if ($pdo !== $this->pdo || ($now - $this->lastUsed) > self::IDLE_NANOSECONDS) {
            $this->entries = [];
            $this->pdo = $pdo;
        }

        $this->lastUsed = $now;
        $prepared = $this->entries[$sql] ?? null;
        if ($prepared === null || $prepared->busy || $transacting && $prepared->returnsRows) {
            return null;
        }

        unset($this->entries[$sql]);
        if ($prepared->broken || $prepared->shape !== $shape) {
            return null;
        }

        $prepared->busy = true;
        $this->entries[$sql] = $prepared;

        return $prepared;
    }

    /**
     * Keeps a statement that ran, unless $sql has one already (busy, so it was not taken) or the SQL is too long.
     */
    public function keep(PDO $pdo, string $sql, Prepared $prepared): void
    {
        if ($pdo !== $this->pdo) {
            $this->entries = [];
            $this->pdo = $pdo;
        }

        $this->lastUsed = (int) hrtime(true);
        if (array_key_exists($sql, $this->entries) || strlen($sql) > self::MAX_SQL_BYTES) {
            return;
        }

        if (count($this->entries) >= self::CAPACITY) {
            $idle = array_find_key($this->entries, static fn(Prepared $entry): bool => !$entry->busy);
            if ($idle === null) {
                return;
            }

            unset($this->entries[$idle]);
        }

        $this->entries[$sql] = $prepared;
    }

    /**
     * Forgets a statement that failed: it may be in no state to run again.
     */
    public function evict(string $sql, Prepared $prepared): void
    {
        if (($this->entries[$sql] ?? null) === $prepared) {
            unset($this->entries[$sql]);
        }
    }

    public function clear(): void
    {
        $this->entries = [];
        $this->pdo = null;
    }
}
