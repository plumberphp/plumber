<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Store;

use App\Extension\Idempotency\Contract\IdempotencyStoreInterface;
use App\Extension\Idempotency\Error\KeyReused;
use App\Extension\Idempotency\Error\RequestInProgress;
use App\Extension\Idempotency\ValueObject\StoredResponse;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * Keys in the idempotency_keys table (database/004_api_patterns.sql), shared by every worker. The primary key makes
 * the claim atomic: of two requests with the same key, one INSERT wins and the other sees its row.
 */
final readonly class PdoIdempotencyStore implements IdempotencyStoreInterface
{
    public function __construct(
        private DatabaseInterface $db,
    ) {}

    #[\Override]
    #[\NoDiscard]
    public function claim(string $principal, string $key, string $fingerprint, int $now): Result
    {
        $id = ['principal' => $principal, 'key' => $key];

        // An expired key, or a claim nobody finished within the lease, is free again: its row goes first, so the
        // INSERT below can take it.
        $this->db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      idempotency_keys
                    WHERE 1=1
                      AND principal = :principal
                      AND idempotency_key = :key
                      AND (
                        created_at <= :expired
                        OR (status IS NULL AND created_at <= :abandoned)
                      )
                    SQL,
                [...$id, 'expired' => $now - self::KEEP_SECONDS, 'abandoned' => $now - self::LEASE_SECONDS],
            )
            ->expect('A DELETE from idempotency_keys violates no constraint.');

        $claimed = $this->db->execute(
            <<<'SQL'
                INSERT INTO
                  idempotency_keys (principal, idempotency_key, fingerprint, created_at)
                VALUES
                  (:principal, :key, :fingerprint, :now)
                SQL,
            [...$id, 'fingerprint' => $fingerprint, 'now' => $now],
        );
        if ($claimed->isOk()) {
            return ok(null);
        }

        // Taken: by an earlier run of this request, or by another one.
        return $this->db
            ->fetchOne(<<<'SQL'
                SELECT
                  fingerprint,
                  status,
                  headers,
                  body
                FROM
                  idempotency_keys
                WHERE 1=1
                  AND principal = :principal
                  AND idempotency_key = :key
                SQL, $id)
            ->mapErr(static fn(RowNotFound $_): RequestInProgress => new RequestInProgress()) // released meanwhile
            ->andThen(static fn(Row $row): Result => match (true) {
                $row->string('fingerprint') !== $fingerprint => err(new KeyReused()),
                $row->isNull('status') => err(new RequestInProgress()),
                default => ok(self::response($row)),
            });
    }

    #[\Override]
    public function complete(string $principal, string $key, StoredResponse $response): void
    {
        $this->db
            ->execute(
                <<<'SQL'
                    UPDATE
                      idempotency_keys
                    SET
                      status = :status,
                      headers = :headers,
                      body = :body
                    WHERE 1=1
                      AND principal = :principal
                      AND idempotency_key = :key
                    SQL,
                [
                    'principal' => $principal,
                    'key' => $key,
                    'status' => $response->status,
                    'headers' => json_encode($response->headers, JSON_THROW_ON_ERROR),
                    'body' => $response->body,
                ],
            )
            ->expect('An UPDATE of idempotency_keys violates no constraint.');
    }

    #[\Override]
    public function release(string $principal, string $key): void
    {
        $this->db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      idempotency_keys
                    WHERE 1=1
                      AND principal = :principal
                      AND idempotency_key = :key
                    SQL,
                [
                    'principal' => $principal,
                    'key' => $key,
                ],
            )
            ->expect('A DELETE from idempotency_keys violates no constraint.');
    }

    private static function response(Row $row): StoredResponse
    {
        /** @var array<string, list<string>> $headers */
        $headers = json_decode($row->string('headers'), associative: true, flags: JSON_THROW_ON_ERROR);

        return new StoredResponse($row->int('status'), $headers, $row->string('body'));
    }
}
