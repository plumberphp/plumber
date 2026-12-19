# Encrypted marketplace orders

A Plumber PHP API that stores Temu orders with the buyer's name, email, phone and address encrypted
(XChaCha20-Poly1305, in the app), finds a buyer's orders through a blind index, and moves every row to a new key
with `bin/rotate-keys.php`. The same code runs on SQLite, MySQL, MariaDB and PostgreSQL; only the schema in
`database/schema/` differs.

The walkthrough, the reasons behind each choice and the rotation steps: <https://plumberphp.dev/database/encryption>.

It installs `plumberphp/*` from this repository's `packages/` (a Composer path repository), so it runs what the
checkout holds; `docker compose` builds from the repository root for the same reason. In your own project, require
the packages from Packagist instead.

```sh
cp .env.example .env                                  # then fill it in
docker compose --profile postgres up --build --wait   # or sqlite (:8081), mysql (:8082), mariadb (:8083); postgres is :8084
docker compose exec app-postgres php bin/rotate-keys.php
```
