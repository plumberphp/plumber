---
description: "Reserve an order's stock under concurrency: an advisory lock per order, a retried transaction, and conditional updates that check and write in one statement."
---

# Reserve stock

Take a lock per order, run the work in a transaction, and make every write check its own condition. `reserve()`
moves the order from `pending` to `reserved` and takes the stock of every line, or of none:

<<< @/examples/app/src/Stock/OrderStock.php#reserve{php}

<ArchifyDiagram name="database-reservation" title="reserve(): the happy path, and every way out" :height="720" />

The lock serializes the requests for one order, so a second one gets `OrderBusy` at once instead of waiting on row
locks. `TransactionRetry` runs the transaction again after a deadlock, a serialization failure or a busy SQLite file.

<<< @/examples/app/src/Stock/OrderStock.php#exclusively{php}

Each status change is a compare-and-set: of two racing requests exactly one moves the order, and the other gets
`WrongStatus`, which also makes a double click harmless.

<<< @/examples/app/src/Stock/OrderStock.php#transition{php}

<ArchifyDiagram name="database-order-status" title="An order's status: every step checks the one before" :height="420" />

`stock >= :needed` makes the `UPDATE` change 0 rows when the stock is short. The `Err(OutOfStock)` then rolls back the
claim and every line taken before it.

<<< @/examples/app/src/Stock/OrderStock.php#take-stock{php}

- Lines are taken in product order, so two orders that share products can't deadlock each other.
- A lost connection or a failed `COMMIT` throws: it never looks like a business answer.

Full code: [`OrderStock.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Stock/OrderStock.php),
[`TransactionRetry.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Stock/TransactionRetry.php),
[`006_stock.sql`](https://github.com/plumberphp/plumber/blob/main/examples/app/database/006_stock.sql),
[the tests](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Unit/OrderStockTest.php).
