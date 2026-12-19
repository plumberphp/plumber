---
description: "Encrypt personal columns in the app with libsodium, find rows by a blind index, and rotate keys without downtime, on SQLite, MySQL, MariaDB and PostgreSQL."
---

# Encrypt personal data

Encrypt the personal columns in the app, so the database and its logs, dumps, backups and replicas only ever hold
ciphertext. libsodium ships with PHP:

<<< @/examples/encryption/src/Crypto/Keyring.php#encrypt{php}

- XChaCha20-Poly1305 is authenticated: a changed byte or a wrong key throws instead of decrypting to garbage.
- A random 24-byte nonce per value: the same buyer encrypts differently each time.
- The context (column, marketplace, order id) is bound in, so a value copied into another row fails to open.

To find a buyer's orders without decrypting, store a blind index next to the ciphertext: an HMAC of the email, under a
key of its own.

<<< @/examples/encryption/src/Crypto/Keyring.php#blind-index{php}

<<< @/examples/encryption/src/Order/MarketplaceOrders.php#store{php}

<ArchifyDiagram name="database-encryption" title="An order in, a buyer's orders out: what is sealed and what is looked up" :height="780" />

To rotate, put the new key last in `ENCRYPTION_KEYS` and deploy, then first and deploy again, then run
`php bin/rotate-keys.php`:

<<< @/examples/encryption/src/Order/MarketplaceOrders.php#rotate{php}

<ArchifyDiagram name="database-encryption-rotation" title="bin/rotate-keys.php: every order onto the current key" :height="620" />

Drop the old key once it seals no order, but keep a copy while backups sealed with it exist.

Full code: [`examples/encryption`](https://github.com/plumberphp/plumber/tree/main/examples/encryption): a schema
per database, tests on all four.
