---
description: "A worked example: reserving an order's stock with a repository, a transaction and a lock."
---

# Example: reserving stock

## Example: reserving an order's stock

Reserving stock is where a shop loses money when concurrency goes wrong: two customers both get the last
unit, a double click reserves twice, a payment lands on a hold that has just been released. This example
handles all of it with plain SQL, and shows how little the package has to add to make that safe.

The database does the hard part: row locks, conditional updates that check and write in one step, and
rollback. `Database` is the thin layer that makes every outcome explicit:

- a business failure (out of stock, wrong status) is an `Err` you have to handle, and `#[\NoDiscard]`
  warns when a `Result` is ignored;
- an infrastructure failure (a lost connection, a failed `COMMIT`) throws, and never looks like a business
  answer;
- `transaction()` commits only an `Ok`, and rolls back on an `Err` or an exception;
- `lock()` is released on every path, and a dead connection is never replaced while the work still needs it,
  which is what keeps a long-lived worker safe.

<ArchifyDiagram name="database-order-status" title="An order's status: every step checks the one before" :height="420" />

### The schema

The order's `status` is a small state machine: `pending` → `reserved` → `paid`, or `reserved` →
`released` when the customer cancels or the hold runs out. Each step only starts from the status before it.

```sql
CREATE TABLE orders (
    id INTEGER PRIMARY KEY,
    status VARCHAR(10) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'reserved', 'paid', 'released')),
    reserved_until TIMESTAMP NULL
);
CREATE INDEX orders_expiry ON orders (status, reserved_until);
CREATE TABLE products (
    id INTEGER PRIMARY KEY,
    stock INTEGER NOT NULL CHECK (stock >= 0)
);
CREATE TABLE order_lines (
    order_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (order_id, product_id),
    FOREIGN KEY (order_id) REFERENCES orders (id),
    FOREIGN KEY (product_id) REFERENCES products (id)
);
```

The same SQL works on SQLite, PostgreSQL and MySQL 8.0.16+ (older MySQL parses a `CHECK` and ignores it).
The foreign keys are table constraints, not `REFERENCES` after a column: MySQL parses that form and ignores
it. Generating the ids is left out, since each server does it differently.
The `CHECK` on `stock` is the last line of defence: the code below never lets the stock go negative, but a
statement written elsewhere without the right `WHERE` gets a `ConstraintViolation` instead of overselling.

### The code

One class with four operations, a status enum, and one class per failure, so that a caller can tell them
apart by type. `transactionWithRetry()` is the one from
[Deadlocks, serialization failures and a busy SQLite file](/database/transactions#deadlocks-serialization-failures-and-a-busy-sqlite-file).

```php
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Reserved = 'reserved';
    case Paid = 'paid';
    case Released = 'released';
}

/** Another request is changing this order right now: try again in a moment. */
final readonly class OrderBusy
{
    public function __construct(public int $orderId) {}
}

final readonly class OrderNotFound
{
    public function __construct(public int $orderId) {}
}

/** The order isn't in the status this step starts from; $status is the one it is in. */
final readonly class WrongStatus
{
    public function __construct(public int $orderId, public OrderStatus $status) {}
}

/** A line asks for more than is in stock; $available is what the transaction saw. */
final readonly class OutOfStock
{
    public function __construct(public int $productId, public int $requested, public int $available) {}
}

final readonly class OrderStock
{
    public function __construct(
        private DatabaseInterface $db,
        private int $lockTimeout = 2,
    ) {}

    /**
     * Takes the stock of every line, or of none, and holds it until $until.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus|OutOfStock>
     */
    public function reserve(int $orderId, DateTimeImmutable $until): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Pending, OrderStatus::Reserved, $until)
            ->andThen(fn(): Result => $this->takeStock($db, $orderId)));
    }

    /**
     * The payment arrived: the reserved stock is sold.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function confirm(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Reserved, OrderStatus::Paid));
    }

    /**
     * Cancelled, or the hold ran out: the stock goes back.
     *
     * @return Result<null, OrderBusy|OrderNotFound|WrongStatus>
     */
    public function release(int $orderId): Result
    {
        return $this->exclusively($orderId, fn(DatabaseInterface $db): Result => $this
            ->transition($db, $orderId, OrderStatus::Reserved, OrderStatus::Released)
            ->andThen(fn(): Result => $this->returnStock($db, $orderId)));
    }

    /**
     * For a scheduled job: releases up to 100 holds that ran out before $now. Safe to run in several workers
     * at once, since each order can only be released once.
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
            ['status' => OrderStatus::Reserved, 'now' => self::utc($now)],
        );

        // OrderBusy (a payment is being confirmed) or WrongStatus (it just was): skip it.
        return count(array_filter(
            $expired,
            fn(Row $order): bool => $this->release($order->int('id'))->isOk(),
        ));
    }

    /**
     * One request at a time per order, in a transaction that runs again after a deadlock.
     *
     * @template E
     *
     * @param Closure(DatabaseInterface): Result<null, E> $work
     *
     * @return Result<null, E|OrderBusy>
     */
    private function exclusively(int $orderId, Closure $work): Result
    {
        return $this->db
            ->lock(
                "order-{$orderId}",
                static fn(DatabaseInterface $db): Result => transactionWithRetry($db, $work),
                timeout: $this->lockTimeout,
            )
            ->mapErr(static fn(object $e): object => $e instanceof LockNotAcquired ? new OrderBusy($orderId) : $e);
    }

    /**
     * Moves the order to $to if it is still in $from. The check and the write are one statement, so no other
     * request can come in between them.
     *
     * @return Result<null, OrderNotFound|WrongStatus>
     */
    private function transition(
        DatabaseInterface $db,
        int $orderId,
        OrderStatus $from,
        OrderStatus $to,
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
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      status
                    FROM
                      orders
                    WHERE 1=1
                      AND id = ?
                    SQL,
                [$orderId],
            )
            ->mapErr(static fn(RowNotFound $_): OrderNotFound => new OrderNotFound($orderId))
            ->andThen(static fn(Row $order): Result => err(
                new WrongStatus($orderId, $order->enum('status', OrderStatus::class)),
            ));
    }

    /** @return Result<null, OutOfStock> */
    private function takeStock(DatabaseInterface $db, int $orderId): Result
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
                $available = $db
                    ->fetchOne(
                        <<<'SQL'
                            SELECT
                              stock
                            FROM
                              products
                            WHERE 1=1
                              AND id = ?
                            SQL,
                        [$product],
                    )
                    ->map(static fn(Row $row): int => $row->int('stock'))
                    ->unwrapOr(0);

                // The Err rolls back the claim and every line taken before this one.
                return err(new OutOfStock($product, $quantity, $available));
            }
        }

        return ok(null);
    }

    /** @return Result<null, never> */
    private function returnStock(DatabaseInterface $db, int $orderId): Result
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
     * In product order: two orders that share products lock those rows in the same order, so they can't
     * deadlock each other.
     *
     * @return list<Row>
     */
    private function lines(DatabaseInterface $db, int $orderId): array
    {
        return $db->fetchAll(
            <<<'SQL'
                SELECT
                  product_id,
                  quantity
                FROM
                  order_lines
                WHERE 1=1
                  AND order_id = ?
                ORDER BY
                  product_id
                SQL,
            [$orderId],
        );
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
```

### Every step is a compare-and-set

`transition()` is the heart of it. `UPDATE orders SET status = :to … WHERE id = :id AND status = :from`
reads the status and writes the new one in a single statement, and the database locks the row while it
does. Whatever runs at the same time, exactly one request moves an order out of a status; every other one
changes 0 rows. 0 rows is then read once more, only to tell the caller why: no such order, or the status it
is in now.

That one rule gives the rest for free:

- **A step sent twice has no second effect.** A double click, or a client that resends after a lost answer,
  gets `WrongStatus` with the status the first request left: `reserved` means it already happened.
- **Racing steps can't both win.** A payment and the expiry job both start from `reserved`: whichever
  commits first decides, and the other gets `WrongStatus(paid)` or `WrongStatus(released)`.
- **No `SELECT … FOR UPDATE`.** The `UPDATE` takes the row lock itself, so there is no read-then-write gap
  to protect.

### Two customers, one last unit

Product 20 has one unit left, and two workers reserve orders 1 and 2 that both want it, at the same moment:

1. Each takes its own order's lock (`order-1`, `order-2`): different names, so neither waits.
2. Each claims its own order: different rows, no conflict.
3. Worker 1 runs `UPDATE products SET stock = stock - 1 WHERE id = 20 AND stock >= 1` first. The stock is 1,
   so it takes the unit, and keeps the row locked until its `COMMIT`.
4. Worker 2 runs the same statement and waits for that row lock.
5. Worker 1 commits; the stock is 0. Worker 2's statement resumes and checks its `WHERE` against the row as
   it is now: `0 >= 1` is false, 0 rows. InnoDB does this at its default `REPEATABLE READ` (an `UPDATE`
   always reads the latest committed row), PostgreSQL at its default `READ COMMITTED`.
6. Worker 2 returns `Err(OutOfStock(20, 1, 0))`. Its transaction rolls back, claim included, so order 2 is
   `pending` again and the customer can change it and try once more.

On SQLite only one connection writes at a time: worker 2's first write waits until worker 1 commits
(`PDO::ATTR_TIMEOUT`), then runs against the committed data, with the same result. If the wait runs out,
`SQLITE_BUSY` is retried by `transactionWithRetry()`. At `REPEATABLE READ` or `SERIALIZABLE` on PostgreSQL,
step 5 is a serialization failure (`40001`) instead: the retry runs worker 2's work again, which then finds
the stock at 0. The answer is the same, one round trip later.

### Why it is built this way

- **The lock is outside the transaction**, so it is held until after the `COMMIT`. It isn't what keeps the
  data right (the compare-and-set does that); it serializes the steps of one order, so a second request
  gets `OrderBusy` at once instead of waiting on row locks and failing later.
- **The stock is taken by a conditional `UPDATE`** (`stock >= :needed`): 0 rows means not enough, with no
  row to read first. The quantity is bound twice under two names, since MySQL refuses
  [a name used twice](/database/query#a-name-used-twice).
- **Lines are taken and returned in product order.** Two orders that share products then lock those rows in
  the same order, and can't deadlock each other. Other code can still deadlock with this: that is what
  the retry is for.
- **Every transaction starts with a write** (the claim). On SQLite a transaction that reads first
  [can't wait for the write lock](/database/transactions#deadlocks-serialization-failures-and-a-busy-sqlite-file).
- **`OutOfStock` is returned, not thrown.** The `Err` rolls back the claim and every line taken before the
  short one. 0 rows is not a failed statement, so a PostgreSQL transaction isn't aborted either.
- **`$available` comes from the same transaction**, after the failed `UPDATE`: good enough for "only 2
  left", but it may have changed by the time the customer reads it.
- **The caller passes the time** (`$until`, `$now`), and the database stores it in UTC: no hidden clock, and
  the expiry job is testable.
- **No side effects inside the work.** `transactionWithRetry()` can run it more than once. Send the email or
  dispatch the event after the method returns `Ok`, when the change is committed.

### Using it

A controller maps each failure to a status code. The `PDOException` cases are not in the `Result`: they
throw, and your error handling answers them (a 500, or a 503 if you map `PDOException` to it).

```php
// POST /orders/{id}/reserve
$status = $stock->reserve($orderId, new DateTimeImmutable('+15 minutes'))->match(
    ok: static fn(): int => 200,
    err: static fn(object $e): int => match (true) {
        // The same request again, after its answer got lost: it already happened.
        $e instanceof WrongStatus && $e->status === OrderStatus::Reserved => 200,
        $e instanceof OrderNotFound => 404,
        $e instanceof OrderBusy, $e instanceof WrongStatus, $e instanceof OutOfStock => 409,
    },
);
```

The payment provider's webhook calls `confirm()`: `WrongStatus(paid)` is a resent webhook (answer 200),
`WrongStatus(released)` a payment that came after the hold was released (refund it, or reserve again). A
hold that ran out but hasn't been released yet can still be confirmed: its stock is still held.

A scheduled job calls `$stock->releaseExpired(new DateTimeImmutable())` every minute. It needs no lock of
its own: two runs at once release each order once, and skip the ones a request is busy with.

### Every way out

| What happens | Where | What comes back | What was written | What to answer |
|---|---|---|---|---|
| Another request is changing the order for 2 s | `lock()` | `Err(OrderBusy)` | nothing: the work never ran | 409, retry in a moment |
| The order doesn't exist | `transition()` | `Err(OrderNotFound)` | nothing | 404 |
| `reserve()` again (a double click, a resend after a lost answer) | `transition()` | `Err(WrongStatus(reserved))` | nothing new | 200: it is the same reservation |
| `reserve()` on a paid or released order | `transition()` | `Err(WrongStatus)` | nothing | 409 |
| A line asks for more than is left | `takeStock()` | `Err(OutOfStock)` with requested and available | nothing: the claim and earlier lines are rolled back | 409, "only N left" |
| `confirm()` again (a resent webhook) | `transition()` | `Err(WrongStatus(paid))` | nothing new | 200 |
| `confirm()` after the hold was released | `transition()` | `Err(WrongStatus(released))` | nothing | refund, or reserve again |
| A deadlock, a serialization failure, `SQLITE_BUSY` | any statement, or the `COMMIT` | rolled back and run again, up to 3 times; then the `PDOException` | nothing until an attempt commits | 503, the client retries |
| The connection is lost | any statement | the `PDOException`, never retried: the dead connection is kept until the lock ends, then dropped | nothing: the server rolls back | 503; the next request reconnects, and the compare-and-set makes the resend safe |
| The `COMMIT` fails | `transaction()` | the `PDOException` | rolled back, or the connection dropped | 503, as above |
| A bug throws in the work | anywhere | the exception, after the rollback; the lock is released | nothing | 500, and a log entry |
| Releasing the lock fails | `lock()` | the work's own result | what the transaction committed | nothing: the connection is dropped, which releases the lock |

<ArchifyDiagram name="database-reservation" title="reserve(): the happy path, and every way out" :height="720" />

### Who does what

| Concern | Handled by |
|---|---|
| Two buyers, one unit | the database: the row lock of a conditional `UPDATE` |
| All lines or none | the database's transaction; `transaction()` commits only an `Ok` |
| A step sent twice, or two steps racing | the compare-and-set on `status` |
| Out of stock, wrong status | your `Err` types; `#[\NoDiscard]` warns when a `Result` is dropped |
| A lost connection, a failed `COMMIT` | a `PDOException`, never an `Err`; rolled back, the dead connection dropped |
| One request per order | `lock()`, released on every path, and with the connection |
| Deadlocks | product order for the ones you can avoid, `transactionWithRetry()` for the rest |
| A worker that lives for thousands of requests | `Database`: one connection, never replaced in the middle of a lock or a transaction |
