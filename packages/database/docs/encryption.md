---
description: "A worked example: marketplace orders stored with the buyer's data encrypted, found by a blind index and moved to a new key, on SQLite, MySQL, MariaDB and PostgreSQL."
---

# Example: encrypting personal data

Orders from a marketplace such as Temu carry the buyer's name, email, phone and address. A database dump, a
backup, a replica or one leaked read-only password would hand all of it out. This example stores that part
encrypted, still finds a buyer's orders by email, moves every row to a new key on demand, and runs unchanged on
SQLite, MySQL, MariaDB and PostgreSQL.

The whole app is [`examples/encryption`](https://github.com/plumberphp/plumber/tree/main/examples/encryption): a
Plumber API, one schema per database, a key rotation script, a Compose file with every server, and tests that run
on all four.

## What is stored, and how

| Column | Stored as | Why |
|---|---|---|
| `buyer` | XChaCha20-Poly1305 ciphertext, base64 | name, email, phone and address: personal data |
| `buyer_email_index` | HMAC-SHA256 of the lower-cased email, hex | finds a buyer's orders without decrypting |
| `key_id` | the id of the key that sealed `buyer` | decryption picks the key; the rotation finds old rows |
| `marketplace`, `external_id`, `total_minor`, `currency` | plain | not personal; queried, summed and deduplicated |

Only what must be secret is encrypted: a ciphertext can't be summed, sorted or joined, so the columns that reports
and the `UNIQUE` key need stay plain.

<ArchifyDiagram name="database-encryption" title="An order in, a buyer's orders out: what is sealed and what is looked up" :height="780" />

## Why the app encrypts, not the database

- **`AES_ENCRYPT()` (MySQL, MariaDB) or pgcrypto (PostgreSQL)** take the key as an SQL argument. It then travels to
  the server and can land in the general or slow query log, `pg_stat_statements` or an error message, and anyone
  who can query the database while the app runs can decrypt too.
- **Tablespace or disk encryption** (InnoDB encryption, an encrypted volume) protects a stolen disk. A `SELECT`, a
  logical dump or a replica still reads plaintext.

Encrypting in the app, the database only ever sees ciphertext: its logs, dumps, backups and replicas hold nothing
readable, and the keys stay in the app's environment. Keep disk encryption and TLS to the server (`DB_SSL_CA`, see
[TLS](/database/#tls)) as well: they cover what this doesn't.

## The keyring

libsodium ships with PHP, so there is no dependency to add:

<<< @/examples/encryption/src/Crypto/Keyring.php

- **XChaCha20-Poly1305 is authenticated.** A changed byte, a truncated value or a wrong key fails to open and throws
  `DecryptionFailed`, instead of decrypting to garbage. That is a defect or tampering, never a business outcome, so
  it throws rather than returning an `Err`.
- **The nonce is 24 random bytes per value.** At that size random nonces never repeat in practice, so there is no
  counter to keep across workers; encrypting the same buyer twice gives two different ciphertexts.
- **The associated data binds each ciphertext to its place**: the column, the order's marketplace and external id
  (known before the `INSERT`, unlike the id, and never changed), and the key id. A value copied into another row, or
  a `key_id` edited by hand, fails to open.
- **Keys are read once, at boot**, and a missing or malformed one stops the app. They are held in
  `SensitiveParameterValue`, so a stack trace or a `var_dump()` doesn't print them. The keyring is immutable, which
  makes it safe to share across a worker's requests.

## Finding a buyer's orders: the blind index

The same email always encrypts differently, so `WHERE buyer = ?` can't find anything. Each row also gets an HMAC of
the normalised email, under a key of its own (`BLIND_INDEX_KEY`), and the lookup compares those:

```php
$orders->findByBuyerEmail('Ada@Example.com'); // WHERE buyer_email_index = HMAC('ada@example.com')
```

Without the key nobody can compute an index to test a guessed address against. What it still gives away: which
rows share an email. And it only answers exact matches, no `LIKE` or ranges. Index only what you have to look up
(here, for a data subject's access or erasure request). Changing `BLIND_INDEX_KEY` means recomputing every index,
so it is not part of the rotation below.

## Rotating keys

`ENCRYPTION_KEYS` lists `id:key` pairs; the first one encrypts, the others only decrypt. Each key is 32 random
bytes, base64-encoded: `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`.

1. **Add the new key last** (`1:old,2:new`) and deploy. Every instance can now read key 2, none writes it yet.
   Putting it first straight away would let a new instance write rows an instance still on the old setting can't
   read, for the length of the rollout.
2. **Move it first** (`2:new,1:old`) and deploy. New orders are sealed with key 2.
3. **Run `php bin/rotate-keys.php`.** It decrypts each order still on an older key and seals it again under the new
   one, 500 rows at a time. Each write is a compare-and-set (`… WHERE id = :id AND key_id = :old_key`), and the run
   holds an advisory lock, so a second run at the same time stops at once with "Another rotation is running."
   Stopped halfway, it continues where it was on the next run. It ends with how many orders each key seals:

   ```text
   Moved 1840 orders to key 2.
   Key 2: 1840 orders
   ```

4. **Drop the old key** (`2:new`) once it seals no order. Keep a copy of it for as long as you keep backups taken
   before the rotation: they were sealed with it.

<ArchifyDiagram name="database-encryption-rotation" title="bin/rotate-keys.php: every order onto the current key" :height="620" />

Rotate on a schedule, and at once when a key may have leaked; the rotation re-encrypts each value with a fresh
nonce, so the old key opens nothing that is stored now.

## The same code on four databases

The repository's SQL is the same everywhere; only the schema differs:

::: code-group

<<< @/examples/encryption/database/schema/sqlite.sql [SQLite]

<<< @/examples/encryption/database/schema/mysql.sql [MySQL and MariaDB]

<<< @/examples/encryption/database/schema/pgsql.sql [PostgreSQL]

:::

- **The ciphertext is base64 in a text column**, not a `BLOB` or `BYTEA`. PDO binds a string as text, which
  PostgreSQL refuses for bytes that aren't valid UTF-8, and base64 reads the same everywhere. It costs a third more
  space.
- **MySQL and MariaDB** share one schema and the `MySql` driver (`DB_DRIVER=mysql`). The base64 and hex columns are
  `ascii_bin`: one byte per character, compared byte by byte. The indexes are declared inside `CREATE TABLE`,
  since MySQL has no `CREATE INDEX IF NOT EXISTS`.
- **SQLite** has the table `STRICT` and the file in WAL mode, so the rotation's writes don't block the readers.
  The rotation's advisory lock is a lock file there (see [locks](/database/transactions#locks)).
- **A resent order** is caught by the `UNIQUE (marketplace, external_id)` key on every database: `execute()` returns
  `Err(ConstraintViolation)`, which `store()` turns into `AlreadyStored` with the stored id. No upsert syntax, which
  differs on each server (`ON DUPLICATE KEY UPDATE`, `ON CONFLICT`).

`DB_DRIVER` picks the driver (`sqlite`, `mysql` or `pgsql`), and the `DB_*` settings of
[`fromEnvironment()`](/database/#configure) do the rest.

## Running it

```sh
cd examples/encryption
cp .env.example .env   # then fill in API_KEY, ENCRYPTION_KEYS and BLIND_INDEX_KEY
docker compose --profile postgres up --build --wait   # or sqlite, mysql, mariadb
curl -H 'authorization: Bearer <API_KEY>' -H 'content-type: application/json' \
  -d '{"order_sn":"PO-1","total":2599,"currency":"EUR",
       "buyer":{"name":"Ada","email":"ada@example.com","phone":"+36 1 234 5678"},
       "shipping_address":{"city":"Budapest"}}' \
  http://127.0.0.1:8084/temu/orders
curl -H 'authorization: Bearer <API_KEY>' 'http://127.0.0.1:8084/orders?email=ada@example.com'
docker compose exec app-postgres php bin/rotate-keys.php
```

The apps answer on 8081 (SQLite), 8082 (MySQL), 8083 (MariaDB) and 8084 (PostgreSQL). The order body is a
simplified shape of the example's own, not Temu's API schema. `tests/run.sh` runs the tests against all three
servers.

## Left out

- **A key management service.** Here the keys come from the environment; in production, read them from a secret
  manager. With envelope encryption (a data key per row, wrapped by a key the service holds), rotating the master
  key rewraps the data keys instead of re-encrypting every value.
- **Logs.** The database holds no plaintext, but a request log with bodies, or a debug page, would. Log ids, not
  payloads, and keep `APP_DEBUG` off.
- **Erasure.** Deleting an order removes it from the database; backups keep it until they expire.
