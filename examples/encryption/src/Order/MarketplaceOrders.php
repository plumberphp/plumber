<?php

declare(strict_types=1);

namespace Marketplace\Order;

use Marketplace\Crypto\Keyring;
use Marketplace\Crypto\ValueObject\Sealed;
use Marketplace\Order\Error\AlreadyStored;
use Marketplace\Order\Error\OrderNotFound;
use Marketplace\Order\ValueObject\Buyer;
use Marketplace\Order\ValueObject\NewOrder;
use Marketplace\Order\ValueObject\Order;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/**
 * Marketplace orders with the buyer encrypted at rest. The same SQL runs on SQLite, MySQL, MariaDB and PostgreSQL;
 * only the schema differs (database/schema/*.sql). The database never sees a key or a plaintext buyer, so its logs,
 * dumps, backups and replicas hold none either.
 */
final readonly class MarketplaceOrders
{
    public function __construct(
        private DatabaseInterface $db,
        private Keyring $keyring,
    ) {}

    // #region store
    /**
     * @return Result<int, AlreadyStored> the new order's id; Err for an order the marketplace sent before
     */
    public function store(NewOrder $order): Result
    {
        $sealed = $this->keyring->encrypt(
            json_encode($order->buyer, JSON_THROW_ON_ERROR),
            self::context($order->marketplace, $order->externalId),
        );

        return $this->db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      marketplace_orders (marketplace, external_id, total_minor, currency, buyer, buyer_email_index, key_id)
                    VALUES
                      (:marketplace, :external_id, :total_minor, :currency, :buyer, :buyer_email_index, :key_id)
                    SQL,
                [
                    'marketplace' => $order->marketplace,
                    'external_id' => $order->externalId,
                    'total_minor' => $order->totalMinor,
                    'currency' => $order->currency,
                    'buyer' => $sealed->ciphertext,
                    'buyer_email_index' => $this->keyring->blindIndex(Buyer::normalizeEmail($order->buyer->email)),
                    'key_id' => $sealed->keyId,
                ],
            )
            ->map(fn(int $_): int => $this->db->lastInsertId())
            // Every column is set, so the only constraint left to break is UNIQUE (marketplace, external_id).
            ->orElse(fn(ConstraintViolation $_): Result => err(new AlreadyStored($this->idOf($order))));
    }

    // #endregion store

    /**
     * @return Result<Order, OrderNotFound>
     */
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne(<<<'SQL'
                SELECT
                  id,
                  marketplace,
                  external_id,
                  total_minor,
                  currency,
                  buyer,
                  key_id
                FROM
                  marketplace_orders
                WHERE 1=1
                  AND id = ?
                SQL, [$id])
            ->mapErr(static fn(RowNotFound $_): OrderNotFound => new OrderNotFound($id))
            ->map($this->open(...));
    }

    /**
     * Every order of one buyer, found through the blind index: no row is decrypted to search, only the matches.
     *
     * @return list<Order>
     */
    public function findByBuyerEmail(string $email): array
    {
        return array_map($this->open(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id,
                  marketplace,
                  external_id,
                  total_minor,
                  currency,
                  buyer,
                  key_id
                FROM
                  marketplace_orders
                WHERE 1=1
                  AND buyer_email_index = ?
                ORDER BY
                  id
                SQL,
            [$this->keyring->blindIndex(Buyer::normalizeEmail($email))],
        ));
    }

    // #region rotate
    /**
     * Moves every order sealed with an older key to the current one, $batch rows at a time: decrypt, encrypt again
     * with a fresh nonce, and write back only while the row still has the old key id (a compare-and-set). Holds an
     * advisory lock, so a second run at the same time gets Err(LockNotAcquired) instead of repeating the work. Safe to
     * stop and start again: the rows already moved aren't selected again.
     *
     * @return Result<int, LockNotAcquired> the orders moved
     */
    public function rotate(int $batch = 500): Result
    {
        return $this->db->lock('marketplace-orders-rotate', function (DatabaseInterface $db) use ($batch): Result {
            $moved = 0;
            $after = 0;
            do {
                $rows = $db->fetchAll(
                    <<<'SQL'
                        SELECT
                          id,
                          marketplace,
                          external_id,
                          buyer,
                          key_id
                        FROM
                          marketplace_orders
                        WHERE 1=1
                          AND key_id <> :current
                          AND id > :after
                        ORDER BY
                          id
                        LIMIT
                          :batch
                        SQL,
                    ['current' => $this->keyring->currentKeyId, 'after' => $after, 'batch' => $batch],
                );
                foreach ($rows as $row) {
                    $context = self::context($row->string('marketplace'), $row->string('external_id'));
                    $old = new Sealed($row->int('key_id'), $row->string('buyer'));
                    $new = $this->keyring->encrypt($this->keyring->decrypt($old, $context), $context);
                    $moved += $db
                        ->execute(
                            <<<'SQL'
                                UPDATE
                                  marketplace_orders
                                SET
                                  buyer = :buyer,
                                  key_id = :new_key
                                WHERE 1=1
                                  AND id = :id
                                  AND key_id = :old_key
                                SQL,
                            [
                                'buyer' => $new->ciphertext,
                                'new_key' => $new->keyId,
                                'id' => $row->int('id'),
                                'old_key' => $old->keyId,
                            ],
                        )
                        ->expect('an UPDATE of two NOT NULL columns breaks no constraint');
                    $after = $row->int('id');
                }
            } while (count($rows) === $batch);

            return ok($moved);
        });
    }

    // #endregion rotate

    /**
     * How many orders each key seals. A key that is not the current one and seals none can leave ENCRYPTION_KEYS.
     *
     * @return array<int, int> key id => orders
     */
    public function keyUsage(): array
    {
        $usage = [];
        foreach ($this->db->query(<<<'SQL'
            SELECT
              key_id,
              COUNT(*) AS orders
            FROM
              marketplace_orders
            GROUP BY
              key_id
            ORDER BY
              key_id
            SQL) as $row) {
            $usage[$row->int('key_id')] = $row->int('orders');
        }

        return $usage;
    }

    /**
     * What a buyer ciphertext is bound to: its column and its order's natural key, which is known before the INSERT
     * (the id isn't) and never changes. JSON, so no marketplace and external id can run together into another pair.
     */
    private static function context(string $marketplace, string $externalId): string
    {
        return json_encode(['marketplace_orders.buyer', $marketplace, $externalId], JSON_THROW_ON_ERROR);
    }

    private function open(Row $row): Order
    {
        $context = self::context($row->string('marketplace'), $row->string('external_id'));
        $json = $this->keyring->decrypt(new Sealed($row->int('key_id'), $row->string('buyer')), $context);
        /** @var array{name: string, email: string, phone: string, address: array<array-key, string>} $buyer */
        $buyer = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);

        return new Order(
            $row->int('id'),
            $row->string('marketplace'),
            $row->string('external_id'),
            $row->int('total_minor'),
            $row->string('currency'),
            Buyer::fromArray($buyer),
        );
    }

    private function idOf(NewOrder $order): int
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      id
                    FROM
                      marketplace_orders
                    WHERE 1=1
                      AND marketplace = ?
                      AND external_id = ?
                    SQL,
                [$order->marketplace, $order->externalId],
            )
            ->expect('the UNIQUE key that refused the INSERT has a row')
            ->int('id');
    }
}
