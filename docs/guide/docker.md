---
description: "Development and production images on serversideup/php with FrankenPHP, compose files, secrets."
---

# Docker

The repository ships a multi-stage image on [`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/):
FrankenPHP (Caddy) as the unprivileged `www-data` user on port 8080, a health check on `/up`, and
MariaDB 11.8 in Compose.

## Development

```sh
cp .env.example .env      # optional: USER_ID/GROUP_ID, DB_*, USER_STORAGE, …
docker compose up -d --wait
curl localhost:8080/users
```

- bind mount of the repository, classic mode, opcache off, `APP_DEBUG=true`;
- `composer install` on first start;
- the port binds to `127.0.0.1` only (`APP_BIND`), because debug responses carry stack traces;
- MariaDB applies `example/database/*.sql` on the first start of an empty volume.

### Profiling and load testing

The development image includes the [SPX](https://github.com/NoiseByNorthwest/php-spx) profiler (build
arg `WITH_SPX`, key `SPX_KEY`, private networks only). Open `http://localhost:8080/?SPX_KEY=dev&SPX_UI_URI=/`
to profile requests in the browser.

[oha](https://github.com/hatoo/oha) runs inside the Compose network under the `tools` profile:

```sh
docker compose run --rm oha -z 10s -c 32 --no-tui http://app:8080/hello
```

## Production

```sh
API_KEY=$(openssl rand -hex 32) DB_PASSWORD=… \
  docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
```

| | |
|---|---|
| Worker mode | wired in Caddy: `CADDY_PHP_SERVER_OPTIONS` imports `worker.caddyfile` |
| PHP | opcache on, timestamps not validated, `composer install --no-dev`, authoritative classmap |
| Secrets | the overlay refuses to start without `API_KEY` and `DB_PASSWORD` |
| Filesystem | code and vendor root-owned and baked in; container read-only with tmpfs for `/tmp`, `/config`, `/data` |
| Privileges | `cap_drop: [ALL]`, `no-new-privileges`; Composer removed; FrankenPHP's unused port-binding capability stripped |
| Client address | `TRUSTED_PROXY=off`: the TCP peer, never `X-Forwarded-For`. Behind a real proxy, set its preset |

TLS, HSTS, request-size limits at the edge and rate limiting belong to the proxy in front.

To put an app on a host, see [Deployment](/guide/deployment): a smaller, self-contained project with SQLite on Fly.io.

<ArchifyDiagram name="production" title="Production deployment with Docker Compose" :height="340" />

## Layout

```
packages/       the plumberphp/* packages: src/, tests/, docs/, skills/ each
example/        demo app (App\): bootstrap.php, public/index.php, worker.php, src/, database/
examples/fly/   standalone SQLite app for Fly.io (see Deployment)
bench/          router and dispatch benchmarks
docker/         Caddy worker config, entrypoint hook, SPX ini
docs/           this site
```
