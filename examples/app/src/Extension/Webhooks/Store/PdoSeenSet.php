<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Store;

use App\Extension\Webhooks\Contract\SeenSetInterface as SeenSet;
use Plumber\Database\Contract\DatabaseInterface as Database;

/**
 * The ids in the webhook_seen table (database/007_webhook_seen.sql), shared by every worker: the primary key is the
 * duplicate check, so of two deliveries racing each other exactly one is handled. Each add() deletes the rows older
 * than KEEP_SECONDS first.
 */
final readonly class PdoSeenSet implements SeenSet
{
    public function __construct(
        private Database $db,
    ) {}

    #[\Override]
    public function add(string $id, int $now): bool
    {
        $this->db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      webhook_seen
                    WHERE 1=1
                      AND seen_at <= :expired
                    SQL,
                ['expired' => $now - self::KEEP_SECONDS],
            )
            ->expect('A DELETE from webhook_seen violates no constraint.');

        return $this->db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      webhook_seen (id, seen_at)
                    VALUES
                      (:id, :now)
                    SQL,
                ['id' => hash('sha256', $id), 'now' => $now],
            )
            ->isOk();
    }

    #[\Override]
    public function forget(string $id): void
    {
        $this->db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      webhook_seen
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => hash('sha256', $id)],
            )
            ->expect('A DELETE from webhook_seen violates no constraint.');
    }
}
