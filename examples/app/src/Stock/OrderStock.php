<?php

declare(strict_types=1);

namespace App\Stock;

use App\Stock\Enum\StockStatus;
use App\Stock\Error\{OrderBusy, OrderNotFound, OutOfStock, WrongStatus};
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Plumber\Database\Contract\DatabaseInterface as Database;
use Plumber\Database\Error\{LockNotAcquired, RowNotFound};
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/**
 * Reserves an order's stock: every line or none, safe when requests race. The database does the hard part (row
 * locks, conditional updates that check and write in one step, rollback); a business failure is an Err the caller
 * must handle, and a lost connection or a failed COMMIT throws.
 */
final readonly class OrderStock
{
    public function __construct(
        private Database $db,
        private int $lockTimeout = 2,
    ) {}

    // #region reserve
    /**
     * Takes the stock of every line, or of none, and holds it until $until.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus|OutOfStock>
     */
    public function reserve(int $orderId, DateTimeImmutable $until): Result
    {
        return $this->exclusively($orderId, fn(Database $db): Result => $this
            ->transition($db, $orderId, StockStatus::Pending, StockStatus::Reserved, $until)
            ->andThen(fn(): Result => $this->takeStock($db, $orderId)));
    }

    // #endregion reserve

    /**
     * The payment arrived: the reserved stock is sold.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function confirm(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(Database $db): Result => $this
            ->transition($db, $orderId, StockStatus::Reserved, StockStatus::Paid));
    }

    /**
     * Cancelled, or the hold ran out: the stock goes back.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function release(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(Database $db): Result => $this
            ->transition($db, $orderId, StockStatus::Reserved, StockStatus::Released)
            ->andThen(fn(): Result => $this->returnStock($db, $orderId)));
    }

    /**
     * For a scheduled job: releases up to 100 holds that ran out before $now. Safe to run in several workers at once,
     * since each order can only be released once.
     *
     * @return int the orders released
     */
    public function releaseExpired(DateTimeImmutable $now): int
    {
        $expired = $this->db->fetchAll(
            <<<'SQL'
                SELECT
                  id
                FROM
                  orders
                WHERE 1=1
                  AND status = :status
                  AND reserved_until < :now
                ORDER BY
                  reserved_until
                LIMIT
                  100
                SQL,
            ['status' => StockStatus::Reserved, 'now' => self::utc($now)],
        );

        // OrderBusy (a payment is being confirmed) or WrongStatus (it just was): skip it.
        return count(array_filter($expired, fn(Row $order): bool => $this->release($order->int('id'))->isOk()));
    }

    // #region exclusively
    /**
     * One request at a time per order, in a transaction that runs again after a deadlock.
     *
     * @template E of object
     *
     * @param Closure(Database): Result<null, E> $work
     *
     * @return Result<null, E|OrderBusy>
     */
    private function exclusively(int $orderId, Closure $work): Result
    {
        // @mago-expect analysis:less-specific-return-statement
        return $this->db
            ->lock(
                "order-{$orderId}",
                static fn(Database $db): Result => TransactionRetry::run($db, $work),
                timeout: $this->lockTimeout,
            )
            ->mapErr(static fn(object $e): object => $e instanceof LockNotAcquired ? new OrderBusy($orderId) : $e);
    }

    // #endregion exclusively

    // #region transition
    /**
     * Moves the order to $to if it is still in $from. The check and the write are one statement, so no other request
     * can come in between them.
     *
     * @return Result<null, OrderNotFound|WrongStatus>
     */
    private function transition(
        Database $db,
        int $orderId,
        StockStatus $from,
        StockStatus $to,
        ?DateTimeImmutable $until = null,
    ): Result {
        $moved = $db
            ->execute(
                <<<'SQL'
                    UPDATE
                      orders
                    SET
                      status = :to,
                      reserved_until = :until
                    WHERE 1=1
                      AND id = :id
                      AND status = :from
                    SQL,
                ['to' => $to, 'until' => $until === null ? null : self::utc($until), 'id' => $orderId, 'from' => $from],
            )
            ->expect('the CHECK allows every status of the enum');
        if ($moved === 1) {
            return ok(null);
        }

        // Nothing moved: a missing order, or one in another status.
        return $db
            ->fetchOne(<<<'SQL'
                SELECT
                  status
                FROM
                  orders
                WHERE 1=1
                  AND id = ?
                SQL, [$orderId])
            ->mapErr(static fn(RowNotFound $_): OrderNotFound => new OrderNotFound($orderId))
            ->andThen(static fn(Row $order): Result => err(
                new WrongStatus($orderId, $order->enum('status', StockStatus::class)),
            ));
    }

    // #endregion transition

    // #region take-stock
    /** @return Result<null, OutOfStock> */
    private function takeStock(Database $db, int $orderId): Result
    {
        foreach ($this->lines($db, $orderId) as $line) {
            $product = $line->int('product_id');
            $quantity = $line->int('quantity');
            $taken = $db
                ->execute(
                    <<<'SQL'
                        UPDATE
                          products
                        SET
                          stock = stock - :quantity
                        WHERE 1=1
                          AND id = :product
                          AND stock >= :needed
                        SQL,
                    ['quantity' => $quantity, 'needed' => $quantity, 'product' => $product],
                )
                ->expect('the WHERE keeps the stock from going below zero');
            if ($taken === 0) {
                // The Err rolls back the claim and every line taken before this one.
                return err(new OutOfStock($product, $quantity, $this->available($db, $product)));
            }
        }

        return ok(null);
    }

    // #endregion take-stock

    private function available(Database $db, int $product): int
    {
        return $db
            ->fetchOne(<<<'SQL'
                SELECT
                  stock
                FROM
                  products
                WHERE 1=1
                  AND id = ?
                SQL, [$product])
            ->map(static fn(Row $row): int => $row->int('stock'))
            ->unwrapOr(0);
    }

    /** @return Result<null, never> */
    private function returnStock(Database $db, int $orderId): Result
    {
        foreach ($this->lines($db, $orderId) as $line) {
            (void) $db
                ->execute(
                    <<<'SQL'
                        UPDATE
                          products
                        SET
                          stock = stock + :quantity
                        WHERE 1=1
                          AND id = :product
                        SQL,
                    ['quantity' => $line->int('quantity'), 'product' => $line->int('product_id')],
                )
                ->expect('adding stock back breaks no constraint');
        }

        return ok(null);
    }

    /**
     * In product order: two orders that share products lock those rows in the same order, so they can't deadlock
     * each other.
     *
     * @return list<Row>
     */
    private function lines(Database $db, int $orderId): array
    {
        return $db->fetchAll(<<<'SQL'
            SELECT
              product_id,
              quantity
            FROM
              order_lines
            WHERE 1=1
              AND order_id = ?
            ORDER BY
              product_id
            SQL, [$orderId]);
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
