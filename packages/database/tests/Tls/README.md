# Testing TLS locally

`TlsTest.php` connects the `MySql` and `Postgres` drivers to real servers that accept TLS only, and checks
what production relies on: the connection is encrypted, a certificate from another CA is refused, a
certificate that names another host is refused, and a plaintext connection never gets through.

The same servers run what the unit tests can only fake with SQLite (`Against a real server`): the advisory
lock SQL of both drivers, a `UNIQUE` violation as `Err(ConstraintViolation)`, the rows an `UPDATE` matches, a
transaction PostgreSQL aborts after a recovered failure (MySQL commits it), `lastInsertId()`, the error
PDO gives for a placeholder left without a value, and a connection the server ends (`KILL` /
`pg_terminate_backend()`), which the next query must replace.

The tests aren't part of `composer check`: without `PLUMBER_DATABASE_TLS=1` they are skipped. The `tls` job of
`.github/workflows/tests.yml` runs them with `run.sh` on every push and pull request.

## Requirements

Docker with Compose, OpenSSL (any 1.1.1+ or 3.x; no mkcert needed), and `composer install` at the
repository root. Ports 13306 and 15432 on loopback must be free.

## Run

```sh
packages/database/tests/Tls/run.sh            # certificates (first run), servers, tests, cleanup
KEEP=1 packages/database/tests/Tls/run.sh     # leave the servers running afterwards
packages/database/tests/Tls/run.sh --filter=Postgres   # extra arguments go to Pest
```

## Step by step

1. **Certificates.** `./certs.sh` writes them to `./certs` (gitignored): a test CA (`ca.crt`), a rogue
   CA nobody trusts (`rogue-ca.crt`), and two server certificates signed by the test CA:
   `mariadb.crt` names `127.0.0.1` only, `postgres.crt` names `localhost` only. Run it again to
   replace them (they are valid for 825 days).
2. **Servers.** `docker compose -f compose.yaml up -d --wait` starts:
   - MariaDB 11.8 on `127.0.0.1:13306` and `[::1]:13306` with `--require-secure-transport=ON`;
   - PostgreSQL 17 on `127.0.0.1:15432` with `ssl=on` and a `pg_hba.conf` that rejects
     `hostnossl`. PostgreSQL refuses a key other users can read, so the entrypoint copies it in as
     `postgres`, mode 600.

   Database `app`, user `app`, password `secret`. Data lives in tmpfs: nothing survives `down`.
3. **Tests.** From the repository root:
   `PLUMBER_DATABASE_TLS=1 vendor/bin/pest --test-directory=packages packages/database/tests/Tls/TlsTest.php`
4. **Clean up.** `docker compose -f packages/database/tests/Tls/compose.yaml down`.

## Try it by hand

With the servers up (`KEEP=1`), from this directory:

```sh
# MariaDB: Ssl_cipher is set when the session is encrypted
docker compose exec mariadb mariadb -uapp -psecret --ssl-ca=/certs/ca.crt -h127.0.0.1 \
  -e "SHOW SESSION STATUS LIKE 'Ssl_cipher'"

# PostgreSQL from the host, verifying the certificate and the host name
PGPASSWORD=secret psql "host=localhost port=15432 dbname=app user=app sslmode=verify-full sslrootcert=certs/ca.crt" \
  -c 'SELECT ssl, version, cipher FROM pg_stat_ssl WHERE pid = pg_backend_pid()'

# the certificate chain, as a client sees it
openssl s_client -connect 127.0.0.1:15432 -starttls postgres -CAfile certs/ca.crt </dev/null | grep -E 'Verify|subject'
```

The app connects the same way through the environment:

```dotenv
DB_HOST=localhost
DB_PORT=15432
DB_DATABASE=app
DB_USERNAME=app
DB_PASSWORD=secret
DB_SSLMODE=verify-full
DB_SSL_CA=/absolute/path/to/packages/database/tests/Tls/certs/ca.crt
```

## What the tests found out about the clients

- pdo_mysql (mysqlnd) verifies the certificate **and the host name** as soon as a CA bundle is given;
  `MySql` still sets `Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true` so a changed default can't turn it
  off. `localhost` means the Unix socket to pdo_mysql, so the MariaDB certificate names `127.0.0.1`.
- libpq checks the host name only with `verify-full`; `verify-ca` accepts any certificate from the CA,
  and `require` (without a root certificate) any certificate at all. Use `verify-full` in production.
