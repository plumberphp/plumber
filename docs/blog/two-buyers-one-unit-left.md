---
title: Two buyers, one unit left
description: "One unit in stock, two checkouts at once, both sell it. Why SELECT-then-UPDATE oversells, and the conditional update, lock and retry that fix it."
publishedAt: 2026-12-20T09:30:00+01:00
tags: [database, concurrency]
coverAlt: "Two pipes join at one tee. On the single pipe out sit a copper valve and a gauge near empty, and one last drop falls from its end."
references:
  - title: "A Critique of ANSI SQL Isolation Levels (Berenson et al., SIGMOD 1995)"
    url: https://arxiv.org/abs/cs/0701157
    kind: paper
    note: Defines P4, Lost Update (r1[x] w2[x] w1[x]), the read-decide-write race, and shows READ COMMITTED allows it.
  - title: "PostgreSQL: 13.2.1. Read Committed Isolation Level"
    url: https://www.postgresql.org/docs/current/transaction-iso.html#XACT-READ-COMMITTED
    kind: docs
    note: Why a plain SELECT sees a snapshot, and how a waiting UPDATE re-checks its WHERE against the row that was committed.
  - title: "PostgreSQL: 13.3.2. Row-Level Locks"
    url: https://www.postgresql.org/docs/current/explicit-locking.html#LOCKING-ROWS
    kind: docs
    note: What FOR UPDATE and an UPDATE lock, who waits for whom, and when the lock is released.
  - title: "PostgreSQL: SELECT, The Locking Clause"
    url: https://www.postgresql.org/docs/current/sql-select.html#SQL-FOR-UPDATE-SHARE
    kind: docs
    note: SELECT … FOR UPDATE, NOWAIT and SKIP LOCKED, the other way to close the gap.
  - title: "PostgreSQL: 13.5. Serialization Failure Handling"
    url: https://www.postgresql.org/docs/current/mvcc-serialization-failure-handling.html
    kind: docs
    note: Retry the whole transaction on SQLSTATE 40001, and usually on a 40P01 deadlock too.
  - title: "PostgreSQL: 13.3.4. Deadlocks"
    url: https://www.postgresql.org/docs/current/explicit-locking.html#LOCKING-DEADLOCKS
    kind: docs
    note: Why taking locks in a consistent order, like the example's product order, avoids deadlocks.
  - title: "SQLite: Result and Error Codes, SQLITE_BUSY"
    url: https://www.sqlite.org/rescode.html#busy
    kind: docs
    note: The busy code (5) the example's retry treats like a deadlock, next to SQLITE_LOCKED (6).
  - title: "Plumber PHP cookbook: Reserve stock"
    url: https://plumberphp.dev/cookbook/reserve-stock
    kind: docs
    note: The recipe this post stands on, with diagrams of the happy path and the order's statuses.
  - title: "plumberphp/database: Deadlocks, serialization failures and a busy SQLite file"
    url: https://plumberphp.dev/database/transactions#deadlocks-serialization-failures-and-a-busy-sqlite-file
    kind: docs
    note: transaction(), lock(), and which SQLSTATEs are safe to retry.
---

<llm-only>

# Two buyers, one unit left

</llm-only>

One unit of a product is left. Two customers press "Buy" within the same few milliseconds, and both get a
confirmation. Your warehouse now owes someone an item it doesn't have, and every test you wrote passed, because tests
send one request at a time.

## Read, decide, write

The usual checkout reads the stock, decides in PHP, then writes the new number:

```php
$select = $pdo->prepare('SELECT stock FROM products WHERE id = ?');
$select->execute([$productId]);
$stock = (int) $select->fetchColumn();

if ($stock < $quantity) {
    return 'out of stock';
}

$pdo->prepare('UPDATE products SET stock = ? WHERE id = ?')
    ->execute([$stock - $quantity, $productId]);

return 'sold';
```

Each step is correct. The bug is the gap between the `SELECT` and the `UPDATE`: another request can run its own
`SELECT` in it, see the same 1, and make the same decision.

<BlogImage id="two-buyers-one-unit-left/race" alt="A timeline with two lanes, checkout A and checkout B. Both read stock 1, both decide to sell, both write stock 0. The result: two units sold, one was in stock." caption="Both checkouts read 1 before either writes. Both write 0: two units sold, one in stock." />

Nothing fails: no error, no constraint violation, and 0 is a valid number. You find out from the customer. The
database literature has a name for it: a lost update.

## A transaction doesn't close the gap

Wrapping the steps in `BEGIN` and `COMMIT` feels like the fix, and it isn't. At the default isolation levels
(MySQL's REPEATABLE READ, PostgreSQL's READ COMMITTED) a plain `SELECT` takes no lock, so both transactions still read
1, and the second `UPDATE` waits for the first, then writes its own 0. `SELECT … FOR UPDATE` closes the gap, as long
as every code path remembers it. The [reserve-stock recipe](/cookbook/reserve-stock) leaves less to remember.

## Let the UPDATE decide

Move the check into the statement that writes:

<<< @/examples/app/src/Stock/OrderStock.php#take-stock{php}

`stock >= :needed` is the decision, and the database makes it while it holds the row. The second checkout's `UPDATE`
waits for the first one's row lock, then checks its `WHERE` against the committed row (at those default levels an
`UPDATE` reads the latest committed version), finds 0, and matches nothing. `execute()` returns the rows matched, on
every driver, so 0 means one thing: the stock was short. SQLite locks the whole file instead; the retry below covers
it.

<BlogImage id="two-buyers-one-unit-left/fixed" alt="The same two lanes. Checkout A's conditional UPDATE matches one row and commits. Checkout B's UPDATE waits on the row lock, then matches zero rows and returns OutOfStock. One unit sold." caption="The second UPDATE waits on the row, then matches nothing: one sale, and an OutOfStock for the other order." />

## Every line, or none

An order rarely has one line. `reserve()` runs `takeStock()` in a transaction that first moves the order from
`pending` to `reserved`:

<<< @/examples/app/src/Stock/OrderStock.php#reserve{php}

Only an `Ok` commits: `Err(OutOfStock)` rolls back the status change and every line taken before the short one. In
the example's tests, order 2 asks for the product 20 that order 1 just emptied: it gets `OutOfStock(20, 1, 0)`, stays
`pending`, and its unit of product 10 goes back on the shelf. Lines are taken in product order, so two orders that
share products lock them in the same order and can't deadlock each other. The status change is a conditional update
too (`AND status = :from`), so a double click reserves once and the second request gets `WrongStatus`.

## One request per order

`exclusively()` wraps all of it in a named advisory lock, `order-{id}`:

<<< @/examples/app/src/Stock/OrderStock.php#exclusively{php}

It serializes the requests for one order, such as a payment confirmation racing the job that releases expired
holds. A request that can't get it within `lockTimeout` (two seconds by default) gets `Err(OrderBusy)`, and its work
never runs. Our two buyers, though, have two orders and take two different locks: the last unit is protected by the
`UPDATE`, not by the lock.

## When the database says "try again"

Row locks bring two failures that aren't bugs: a deadlock, where the server kills one of two transactions, and, at a
stricter isolation level, a PostgreSQL serialization failure instead of a wait. Either way the server rolled the whole
transaction back, so running it again is safe:

<<< @/examples/app/src/Stock/TransactionRetry.php{php}

It retries SQLSTATE `40001` (MySQL deadlock, PostgreSQL serialization failure), `40P01` (PostgreSQL deadlock) and
SQLite's busy codes 5 and 6, three attempts in all, after a random 10 to 50 ms pause times the attempt number. Any
other `PDOException` is thrown at once. On its second run the losing checkout reads the committed stock and gets
`OutOfStock`. This is safe only because the work touches nothing but the database: a transaction that sent an email
would send it twice, which is why `transaction()` itself never retries.

The whole story, step by step: the race, the conditional `UPDATE` that fixes it, and the retry. Press the
motion control for the guided version; each checkout links to its code.

<ArchifyDiagram name="blog/two-buyers-one-unit-left/last-unit-race" title="Two checkouts race for the last unit: read-then-write, the conditional UPDATE, the retry" />

## An exception is not an answer

`reserve()` returns `Ok`, or an `Err` holding `OrderBusy`, `OrderNotFound`, `WrongStatus` or `OutOfStock`: each
something the database said for certain. A lost connection or a failed `COMMIT` isn't on that list, on purpose. After
one, you don't know what was stored, and "out of stock" would be a guess dressed as a fact. So plumberphp/database
throws:

- `execute()` returns a constraint violation as an `Err`; any other SQL error throws.
- `transaction()` commits only on an `Ok`. A failing `COMMIT` throws its `PDOException` after the rollback, never
  an `Err`.
- A connection lost inside a transaction or a lock is never silently replaced: every later query fails too, instead
  of running outside the transaction.

The example adds `->expect('…')` to each `execute()`: a `CHECK` violation can't happen behind `stock >= :needed`,
so if it ever does, it throws with that message instead of becoming a value nobody handles.

## From Result to HTTP

The example stops at the `Result`; a route decides what the client sees. One way to write it (tried against the
example's tables):

```php
$app->post('/orders/{id:\d+}/reserve', static fn(
    int $id,
    OrderStock $stock,
    Responder $respond,
) => $stock->reserve($id, new DateTimeImmutable('+15 minutes'))->match(
    ok: static fn() => $respond->json(['status' => 'reserved']),
    err: static fn(object $e) => $respond->json(...match (true) {
        $e instanceof OutOfStock => [['available' => $e->available], 409],
        $e instanceof WrongStatus => [['status' => $e->status], 409],
        $e instanceof OrderBusy => [[], 409, ['retry-after' => '1']],
        $e instanceof OrderNotFound => [['error' => 'not found'], 404],
    }),
));
```

| Result | Response |
| --- | --- |
| `Ok` | 200 |
| `Err(OutOfStock)` | 409, with what is left |
| `Err(WrongStatus)` | 409, with the order's status |
| `Err(OrderBusy)` | 409, empty, `Retry-After: 1` |
| `Err(OrderNotFound)` | 404 |
| a thrown `PDOException`: a lost connection, a failed `COMMIT`, a deadlock after the last attempt | 500, logged |

The thrown ones reach `ErrorMiddleware`, which logs them and answers a generic 500. With no `default` arm, an error
type added later fails loudly as a 500 instead of slipping out as a success.

## Where to go next

- [Reserve stock](/cookbook/reserve-stock): the recipe, with diagrams of the happy path and the order's statuses.
- [Transactions and locks](/database/transactions): `transaction()`, `lock()` and the retryable SQLSTATEs.
- [Error handling](/guide/error-handling): `Err` against exceptions, and what the client sees.
- The source: [`examples/app/src/Stock`](https://github.com/plumberphp/plumber/tree/main/examples/app/src/Stock) and
  [its tests](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Unit/OrderStockTest.php).
