---
description: "Keep the schema in SQL files, create tables with script() on every start, and apply each numbered change once."
---

# Schema and migrations

Keep the schema in SQL files and apply them with `script()` from a `bin/migrate.php` that runs before the app serves,
on every start or deploy. Not from `bootstrap.php`: that runs on every boot.

A statement that is safe to run again (`CREATE TABLE IF NOT EXISTS`) can run every time, as in the
[tutorial](/guide/getting-started). A change runs once: number the files and record which ran.

```php
$db->script('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(255) PRIMARY KEY)');

foreach (glob(dirname(__DIR__) . '/database/*.sql') ?: [] as $file) {
    if ($db->fetchOne('SELECT name FROM migrations WHERE name = ?', [basename($file)])->isErr()) {
        $db->script((string) file_get_contents($file));
        $db->execute('INSERT INTO migrations (name) VALUES (?)', [basename($file)])->unwrap();
    }
}
```

- `script()` binds nothing: never pass it request data.
- A failing statement throws and ends the script; a lost connection isn't retried. PostgreSQL rolls the whole
  script back; MySQL and SQLite keep the statements before it, so keep one statement per file there.
- Instances that start together run the loop under one [lock](/database/transactions#locks) with a timeout: one
  applies the files, the others wait, then find them recorded.
- Never edit a file that ran: add the next one.
