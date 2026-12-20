---
title: Encrypt what you still have to find
description: "Seal buyer data in the app so dumps and backups hold ciphertext, find a buyer by email through a blind index, and know what the dump still gives away."
publishedAt: 2027-01-20
tags: [security, database]
coverAlt: "A blue pipe runs through a banded copper casing: a sight glass before it shows drops of water, one after it shows only dark dashes, and a gauge above shows a striped pattern."
references:
  - title: "RFC 8439: ChaCha20 and Poly1305 for IETF Protocols"
    url: https://www.rfc-editor.org/rfc/rfc8439
    kind: rfc
    note: "The cipher and the authenticator behind the sealed values, and what associated data protects."
  - title: "XChaCha: eXtended-nonce ChaCha and AEAD_XChaCha20_Poly1305 (IRTF CFRG draft)"
    url: https://datatracker.ietf.org/doc/draft-irtf-cfrg-xchacha/
    kind: spec
    note: "Why a 24-byte nonce can be picked at random for every value without a counter."
  - title: "PHP manual: sodium_crypto_aead_xchacha20poly1305_ietf_encrypt()"
    url: https://www.php.net/manual/en/function.sodium-crypto-aead-xchacha20poly1305-ietf-encrypt.php
    kind: docs
  - title: "RFC 2104: HMAC"
    url: https://www.rfc-editor.org/rfc/rfc2104
    kind: rfc
    note: "The keyed hash that makes the blind index useless to anyone without its key."
  - title: "CipherSweet: Security properties and threat model"
    url: https://ciphersweet.paragonie.com/security
    kind: docs
    note: "Paragon's design notes on blind indexes, and how much an index leaks about the values behind it."
  - title: "OWASP Cryptographic Storage Cheat Sheet"
    url: https://cheatsheetseries.owasp.org/cheatsheets/Cryptographic_Storage_Cheat_Sheet.html#key-management
    kind: docs
    note: "Where keys live, separating keys by purpose, and rotating them."
  - title: "Plumber PHP cookbook: Encrypt personal data"
    url: https://plumberphp.dev/cookbook/encrypt-personal-data
    kind: docs
    note: "The recipe this post tells, with the tested encryption example app."
---

<llm-only>

# Encrypt what you still have to find

</llm-only>

A buyer's name, email, phone and address shouldn't sit in your database as plain text: dumps get copied to laptops,
backups land in the wrong bucket, replicas and query logs outlive the people who set them up. But support still has
to answer "show me every order of `ada@example.com`", and a column encrypted properly is a column `WHERE` can no
longer search.

This post follows the example app of the [Encrypt personal data](/cookbook/encrypt-personal-data) recipe: Temu
orders with the buyer sealed, found by email, keys rotated while it serves. It ends with what a stolen dump still
tells an attacker.

## Why the app does the encrypting

Encryption in the database or on the disk protects the files from someone who walks off with the disk. Anyone who
can run a query gets plaintext back, and so do `mysqldump`, every backup made that way, every replica and the
query logs.

The example encrypts in PHP instead, before the `INSERT`. The database only ever sees ciphertext and never a key,
so neither do its dumps, backups, replicas or logs. The keys live in the app's environment: `ENCRYPTION_KEYS` and
`BLIND_INDEX_KEY`, each 32 random bytes, and the app refuses to boot without them.

## Sealing one value

libsodium ships with PHP, so there is nothing to install:

<<< @/examples/encryption/src/Crypto/Keyring.php#encrypt{php}

Three properties carry the design:

- **Authenticated.** XChaCha20-Poly1305 adds a 16-byte tag. A flipped byte, a truncated value or the wrong key makes
  `decrypt()` throw `DecryptionFailed` instead of returning garbage.
- **A random nonce per value.** 24 bytes from `random_bytes()`, which is safe at any volume with this cipher.
  Encrypting the same buyer twice gives two unrelated ciphertexts; the tests check exactly that.
- **Bound to its row.** The context, `["marketplace_orders.buyer", marketplace, order number]` plus the key id,
  goes in as associated data. It isn't stored, but it must match to open. Copy Ada's ciphertext onto another
  order, or change its `key_id`, and the read fails.

What lands in the table is `base64(nonce || ciphertext)` in `buyer`, and the id of the key that sealed it in
`key_id`.

## The lookup you just lost

The random nonce is the whole point, and it is also why `WHERE buyer = ?` is gone: no two ciphertexts are equal,
so there is nothing to compare. Decrypting every row to find one buyer doesn't scale either.

The fix is a second column, a blind index: a keyed hash of the email, stored next to the ciphertext.

<<< @/examples/encryption/src/Crypto/Keyring.php#blind-index{php}

Why a keyed hash and not plain SHA-256: email addresses are guessable. With an unkeyed hash, an attacker hashes a
leaked list of a hundred million addresses and joins it against your column. With HMAC, they need
`BLIND_INDEX_KEY` to compute a single guess.

That key is a key of its own. `Keyring::fromEnvironment()` refuses to start when it equals any encryption key,
compared as decoded bytes, since two base64 strings can decode to the same key. It also doesn't change when the
encryption keys rotate, so the index survives a rotation untouched.

The email is normalized before it is hashed. `Buyer::normalizeEmail()` trims it and lower-cases it, so
`Ada@Example.com` and `ada@example.com` are one buyer and not two. Storing an order does both jobs in one `INSERT`:

<<< @/examples/encryption/src/Order/MarketplaceOrders.php#store{php}

A search runs the same steps on the email it is given and asks for an exact match on `buyer_email_index`, an
ordinary database index. Only the rows that match are decrypted.

<BlogImage id="encrypt-what-you-must-find/lookup" alt="A pipe with four steps: the search ' ADA@example.COM ' is trimmed and lower-cased to ada@example.com, HMAC-SHA256 with BLIND_INDEX_KEY turns it into 3f1a9c…e07b, and WHERE index = ? returns orders PO-1 and PO-3." caption="One search: the email is normalized and hashed, the index finds the rows, and only those are opened." />

Two details complete it. The route takes the email in a body, `POST /orders/search {"email": "…"}`: a `GET
/orders?email=` would write the address into access logs, proxies and browser history, the places it was encrypted
to stay out of. The tests check that the `GET` answers 404.

And the index only answers "equal". No `LIKE '%@example.com'`, no prefix search, no `ORDER BY email`. Each of
those would need an index of its own, and each would give away something of its own.

Press play for both directions:

<ArchifyDiagram name="blog/encrypt-what-you-must-find/database-encryption.story" title="Sealed on the way in, found by index on the way out" :height="560" />

## What the dump still tells an attacker

Say the worst happens and a full dump of `marketplace_orders` leaks.

<BlogImage id="encrypt-what-you-must-find/dump" alt="Three rows of marketplace_orders as a dump has them: id, external_id and total_minor readable; buyer as base64 ciphertext of different lengths; orders 1 and 3 share the buyer_email_index 3f1a9c…e07b; key_id 1, 1 and 2." caption="Readable: what you left in the clear. Sealed: the buyer. Equal indexes: the price of the lookup." />

What the attacker can't do:

- **Read a buyer.** Name, email, phone and address of every order are ciphertext. The tests assert that the stored
  `buyer` contains none of "Ada", the email, the phone number or the city.
- **Test a guess.** Without `BLIND_INDEX_KEY`, "is `bob@example.com` a customer?" has no answer in the dump.
- **Rearrange buyers quietly.** With write access to the table, swapping two orders' `buyer` values or editing one
  makes the next read throw `DecryptionFailed`. Wrong data never reaches a response.

What the attacker still learns:

- **Everything left in the clear.** Marketplace, order number, total, currency, and the order of insertion from the
  ids. Decide column by column what counts as personal; the example seals only the buyer.
- **Which orders share a buyer.** Equal indexes mean the same email. Nobody is named, but the attacker can count:
  one buyer with forty orders stands out. That equality is the price of the lookup.
- **Roughly how long each buyer record is.** The cipher adds a fixed tag and nonce but doesn't pad, so a long
  address makes a long ciphertext.
- **Which key sealed each row.** `key_id` is stored in the clear; it has to be, to pick the key that opens it.

And the limit of the whole scheme: the keys sit in the app's environment. An attacker who has the app server has
the keys, and none of the above holds. Encrypting in the app moves the secret off the database; it doesn't make it
go away.

## Rotating the key while you serve

`ENCRYPTION_KEYS` is a list of `id:base64` pairs. The first one seals; the others only open, and every row records
its `key_id`. A rotation takes three deploys and one command:

```sh
ENCRYPTION_KEYS=1:…          # before
ENCRYPTION_KEYS=1:…,2:…      # deploy: every instance can open key 2
ENCRYPTION_KEYS=2:…,1:…      # deploy: key 2 seals new orders
php bin/rotate-keys.php      # moves the older orders onto key 2
ENCRYPTION_KEYS=2:…          # deploy, once key 1 seals nothing
```

The first deploy only adds the key. During a rolling deploy, old and new instances serve side by side; if a new
one sealed an order with key 2 before every old one knew that key, an old one would fail to open it. Adding the key
first, and making it current in a second deploy, closes that window.

`MarketplaceOrders::rotate()` then moves the rest, 500 rows at a time: decrypt with the old key, encrypt with the
current one under a fresh nonce, and write back with `WHERE id = :id AND key_id = :old_key`, so a row is replaced
only while it still carries the old key id. It holds an [advisory lock](/database/transactions): a second run at
the same time exits with "Another rotation is running." Moved rows aren't selected again, so stopping halfway and
starting again is safe. It ends by printing how many orders each key seals.

<BlogImage id="encrypt-what-you-must-find/rotation" alt="Five steps on a timeline: before, ENCRYPTION_KEYS 1:… seals with key 1 and three orders use key 1; deploy 1:…,2:… still seals with key 1; deploy 2:…,1:… seals with key 2 and a fourth order uses key 2; the rotation moves the three old orders to key 2; the last deploy keeps only 2:…." caption="Three orders on key 1, one new one on key 2; the rotation moves the three, and key 1 can go." />

That is the test suite's rotation case: a rotation in batches of two moves three orders, a second run moves none,
and a keyring holding only key 2 still finds all four by email.

Two things stay. Keep a copy of a retired key while backups sealed with it exist, or those backups can't be read.
And `BLIND_INDEX_KEY` doesn't take part: replacing it means decrypting every email to compute a new index, and the
example has no script for that.

## Where to go next

- The recipe: [Encrypt personal data](/cookbook/encrypt-personal-data), with diagrams of the store, the lookup and
  the rotation.
- The package: [plumberphp/database](/database/), the `Result`-based layer the example runs on.
- The code: [`examples/encryption`](https://github.com/plumberphp/plumber/tree/main/examples/encryption), a schema
  per database and tests that run on SQLite, MySQL, MariaDB and PostgreSQL.
