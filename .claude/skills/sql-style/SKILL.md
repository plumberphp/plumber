---
name: sql-style
description: Formats SQL in this repository's house style (one clause keyword per line, its body indented below it, one item per line, `WHERE 1=1` followed by one `AND` per condition). Use when writing or editing SQL anywhere in the repo, inside PHP nowdocs (`<<<'SQL'`), `.sql` migrations, docs or skills, and when the user asks to reformat, tidy or "pretty print" a query.
---

# SQL style

Formatting only. Never change what a query does: same tables, columns, placeholders, order of operations.

## Rules

1. Keywords UPPERCASE; identifiers as they are.
2. Every clause keyword on its own line at the base indent: `SELECT`, `FROM`, `WHERE`, `GROUP BY`,
   `HAVING`, `ORDER BY`, `LIMIT`, `OFFSET`, `INSERT INTO`, `VALUES`, `UPDATE`, `SET`, `DELETE FROM`,
   `ON CONFLICT`, `RETURNING`, `WITH`.
3. The clause body goes on the following lines, indented 2 spaces, one item per line, comma at the end
   of the line (never leading commas).
4. `WHERE` is always `WHERE 1=1`, then each condition on its own line as `  AND <condition>`. An `OR`
   stays inside parentheses on a single `AND` line, or is split the same way inside the parentheses
   when long.
5. `JOIN` lines sit in the `FROM` body, indented like the first table, with `ON` on the same line.
6. Short lists (an `INSERT` column list, a `VALUES` tuple, an `IN (...)` list) may stay on one line
   when they fit in ~100 characters; otherwise one item per line.
7. Subqueries and CTE bodies follow the same rules, indented one more level inside their parentheses.

## In PHP

SQL goes in a nowdoc so the closing marker strips the indent and nothing is interpolated:

```php
$this->database->execute(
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
    ['principal' => $principal, 'key' => $key, /* ... */],
);
```

Run `composer check` afterwards if PHP files changed (mago formats the PHP around the nowdoc, not the
SQL inside it).

## Examples

Before:

```sql
UPDATE idempotency_keys
                SET status = :status, headers = :headers, body = :body
                WHERE principal = :principal AND idempotency_key = :key
```

After:

```sql
UPDATE
  idempotency_keys
SET
  status = :status,
  headers = :headers,
  body = :body
WHERE 1=1
  AND principal = :principal
  AND idempotency_key = :key
```

Select with a join:

```sql
SELECT
  u.id,
  u.email,
  COUNT(o.id) AS orders
FROM
  users AS u
  LEFT JOIN orders AS o ON o.user_id = u.id
WHERE 1=1
  AND u.deleted_at IS NULL
  AND (u.role = :admin OR u.role = :owner)
GROUP BY
  u.id,
  u.email
ORDER BY
  orders DESC
LIMIT
  :limit
```

Insert / upsert:

```sql
INSERT INTO
  rate_limits (bucket, hits, reset_at)
VALUES
  (:bucket, 1, :reset_at)
ON CONFLICT (bucket) DO UPDATE
SET
  hits = rate_limits.hits + 1
RETURNING
  hits,
  reset_at
```

Delete:

```sql
DELETE FROM
  idempotency_keys
WHERE 1=1
  AND created_at < :cutoff
```

## Why `WHERE 1=1` is safe

`1=1` is a constant-true predicate. Every planner folds it away before planning, so it never changes the
plan, whether or not the tables have indexes, primary keys or foreign keys. Checked on 2026-12-11 with
tables that had no keys or indexes at all:

- MariaDB 11.8: `EXPLAIN EXTENDED` + `SHOW WARNINGS` prints the rewritten query with `1=1` gone; plans
  for `SELECT ... JOIN` and `UPDATE` are identical with and without it.
- SQLite 3: `EXPLAIN QUERY PLAN` gives the same scans and join strategy with and without it.
- PostgreSQL folds constant expressions in the planner the same way (not run live).

A cross join comes from a missing join condition (`FROM a, b` or a `JOIN` without `ON`), never from
`1=1`; missing indexes make a query slow by forcing full scans, again with or without `1=1`. So when
reviewing, check that every joined table has its `ON` condition; don't blame `1=1`.
