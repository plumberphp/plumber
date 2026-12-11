---
description: "Run the example app in Docker: a development image with a bind mount and profiler, a production image in FrankenPHP worker mode, required secrets, and what to check when it does not start."
---

# Docker

The example app's `Dockerfile` (`examples/app/`) has two targets built on
[`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/). Compose runs either one
next to MariaDB 11.8. Every command below runs from `examples/app/`; the image itself is built from the repository
root, because the app installs the packages from `packages/` through a Composer path repository.

- **`development`** serves the repository from a bind mount, with debug output on.
- **`production`** bakes the code into the image and runs it in [worker mode](/guide/runtimes): FrankenPHP boots
  the app once and serves many requests from memory.

Both run FrankenPHP (a PHP application server built on Caddy) as the unprivileged `www-data` user on port 8080,
and both ask `/up` for their health check.

## Development

```sh
cd examples/app
cp .env.example .env      # optional: USER_ID/GROUP_ID, DB_*, USER_STORAGE, …
docker compose up -d --wait
curl localhost:8080/users
```

```json
{"data":[],"next":null}
```

What you get:

- the repository bind-mounted into the container, in classic mode: every request boots the app again, so a saved
  file takes effect on the next request;
- opcache off and `APP_DEBUG=true`, so error responses carry the exception and its stack trace;
- `composer install` on the first start (`docker/entrypoint.d/60-composer-install.sh`);
- the port bound to `127.0.0.1` only (`APP_BIND`), because of those stack traces;
- MariaDB applies `database/*.sql` the first time it starts on an empty volume. Later changes to those
  files are not applied: `docker compose down -v` deletes the volume, and the next `up` starts from the files.

When something goes wrong:

| Symptom | Cause and fix |
|---|---|
| `port is already allocated` | Port 8080 is taken on the host: set `APP_PORT=8081` in `.env`. |
| Files created by the container belong to another user (Linux) | Set `USER_ID` and `GROUP_ID` to `id -u` and `id -g`, then `docker compose build`. |
| `500` with `"exception"` in the body | That is debug mode working: read `class`, `message`, `file` and `line`. `docker compose logs app` has the same trace. |

`USER_STORAGE=memory` swaps the user repository for an in-memory one (the binding is in
`bootstrap.php`). Users are lost on restart, and MariaDB still starts.

### Profiling and load testing

The development image includes the [SPX](https://github.com/NoiseByNorthwest/php-spx) profiler. The build argument
`WITH_SPX=false` leaves it out. Open `http://localhost:8080/?SPX_KEY=dev&SPX_UI_URI=/` to profile requests in the
browser; `SPX_KEY` is set in `.env` and only loopback and private Docker networks are let in
(`docker/php/spx.ini`).

[oha](https://github.com/hatoo/oha) runs inside the Compose network under the `tools` profile, so the host's port
forwarding is not part of the measurement:

```sh
docker compose run --rm oha -z 10s -c 32 --no-tui http://app:8080/hello
```

`-z` is the duration, `-c` the number of concurrent connections. The development image runs classic mode with
opcache off: measure the production image (below) for numbers that mean anything.

## Production

```sh
export API_KEY=$(openssl rand -hex 32) DB_PASSWORD=$(openssl rand -hex 16)
docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
curl localhost:8080/up
```

```json
{"status":"ok"}
```

Compose reads both variables for every command, `ps`, `logs` and `down` included, so a new shell needs them
again, with the same values. Put them in `.env` to keep them. Started the development stack before? Run
`docker compose down -v` first (see [Secrets](#secrets)).

`compose.production.yaml` changes the development setup in these ways:

| | |
|---|---|
| Worker mode | wired in Caddy, not detected by the app: `CADDY_PHP_SERVER_OPTIONS` imports `docker/caddy/worker.caddyfile`, which sends every request to `examples/app/worker.php` |
| PHP | opcache on; the base image does not recheck file timestamps (`PHP_OPCACHE_VALIDATE_TIMESTAMPS=0` is its default); `composer install --no-dev`; authoritative classmap |
| Secrets | the overlay refuses to start without `API_KEY` and `DB_PASSWORD` |
| Filesystem | code and `vendor/` root-owned and baked in; the container is read-only, with tmpfs for `/tmp`, `/config` and `/data` |
| Privileges | `cap_drop: [ALL]` and `no-new-privileges`; Composer removed from the image; FrankenPHP's unused port-binding capability stripped |
| Client address | `TRUSTED_PROXY=off`: the TCP peer, never `X-Forwarded-For`. Behind a real proxy, set the preset for that proxy (`/etc/frankenphp/trusted-proxy/` in the image) |

The port is still bound to `127.0.0.1`. To reach it from other machines, set `APP_BIND=0.0.0.0` and put a
proxy in front: the container speaks plain HTTP. TLS, HSTS, request-size limits and rate limiting belong to that
proxy.

### Secrets

Without them, Compose stops before building anything, with a line like this for each missing variable:

```text
error while interpolating services.app.environment.API_KEY: required variable API_KEY is missing a value: set API_KEY to a long random secret
```

`API_KEY` is the bearer token for the `/admin` routes:

```sh
curl -X DELETE localhost:8080/admin/users/1                                      # 401
curl -X DELETE localhost:8080/admin/users/1 -H "authorization: Bearer $API_KEY"  # 404 until user 1 exists, then 204
```

`DB_PASSWORD` is the MariaDB user's password, set when the database volume is first created. Changing it later
makes the app fail to connect (`/up` still answers: it does not touch the database) until you change it in MariaDB
too, or run `docker compose down -v`, which deletes the data, and start empty.

### Worker mode: what changes for your code

A worker is one PHP process that handles many requests in a row. Two consequences.

**Changing code means rebuilding.** The worker keeps the booted app, and opcache keeps the files:

```sh
docker compose -f compose.yaml -f compose.production.yaml up -d --build --wait
```

**Nothing built once may hold per-request state.** The container, the router and every middleware instance live
as long as the worker, so a middleware that remembers the current user serves the next request as that user. In
development every request boots the app again, so the bug only shows up in production.
[Getting started](/guide/getting-started#a-worker-mode-pitfall) has the bug and the fix, and the
[runtimes guide](/guide/runtimes#worker-mode) lists the other places state hides: statics, caches, connections.

`examples/app/worker.php` restarts the worker after 10,000 requests (`maxRequests: 10_000`), so a slow leak ends in a
fresh process instead of a full container.

To see why a container is not healthy:

```sh
docker compose -f compose.yaml -f compose.production.yaml ps
docker compose -f compose.yaml -f compose.production.yaml logs app
```

To put an app on a host, see [Deployment](/guide/deployment): a smaller, self-contained project with SQLite on
Fly.io.

<ArchifyDiagram name="production" title="Production deployment with Docker Compose" :height="340" />

## Layout

```
packages/                   the plumberphp/* packages: src/, tests/, docs/, skills/ each
examples/app/               demo app (App\): bootstrap.php, public/index.php, worker.php, src/, database/
examples/app/Dockerfile     development and production targets; compose*.yaml and .env.example beside it
examples/app/docker/        Caddy worker config, entrypoint hook, SPX ini
examples/fly/               standalone SQLite app for Fly.io (see Deployment)
bench/                      router and dispatch benchmarks
docs/                       this site
```
