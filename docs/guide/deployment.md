---
description: "Deploy a Plumber PHP API with SQLite to Fly.io: the project, fly.toml, a volume for the database, secrets, backups and limits."
---

# Deployment

[Fly.io](https://fly.io) runs your Docker image on Machines (small VMs) close to your users, with HTTPS in
front. This page takes a small but complete project, a notes API on SQLite, from an empty Fly account to
`https://<your-app>.fly.dev`. The image Fly runs is the one you run locally with Docker Compose.

## The project

Every file below is the real one from [`examples/fly`](https://github.com/plumberphp/plumber/tree/main/examples/fly),
read when the docs are built. Copy the folder to start your own: it installs the packages from Packagist and
needs nothing else from this repository.

<ProjectTree tree="fly" initial="examples/fly/fly.toml" />

### The app {#the-app}

`bootstrap.php` is the whole application: one SQLite file at `DB_PATH`, three routes.

| Route | Answer |
|---|---|
| `GET /up` | `{"status":"ok"}` once the database answers; Fly's health check |
| `GET /notes` | the 50 newest notes |
| `POST /notes` | `{"text": "…"}` with `Authorization: Bearer <API_KEY>` → `201`; `401` without the key, `422` for an empty or over-long text |

It runs in [worker mode](/guide/runtimes): FrankenPHP boots it once and serves every request from memory, so the
database connection is opened once per worker, not once per request.

### The schema {#the-schema}

`database/schema.sql` is applied on **every start**, before FrankenPHP accepts requests
(`docker/entrypoint.d/50-migrate.sh` → `bin/migrate.php`), so each statement must be safe to run again:
`CREATE TABLE IF NOT EXISTS`, and WAL mode, which SQLite stores in the file.

It can't be Fly's `release_command`: that runs on a temporary Machine **without the volume**, so it would
write to a throwaway disk.

### The image {#the-image}

One production stage on [`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/),
like the repository's own [Docker](/guide/docker#production) image:

- FrankenPHP as the unprivileged `www-data` user on `0.0.0.0:8080`, the port Fly's proxy connects to;
- every request goes to `worker.php` (`docker/caddy/worker.caddyfile`);
- code and `vendor/` root-owned, an authoritative classmap, and Composer removed from the image;
- `/storage` owned by `www-data`: the only place the app writes, where the volume is mounted.

## Run it locally {#run-it-locally}

```sh
cd examples/fly
cp .env.example .env            # then set API_KEY to a secret of your own
docker compose up --build --wait

curl localhost:8080/up
curl localhost:8080/notes
curl -X POST localhost:8080/notes \
  -H "authorization: Bearer $(grep API_KEY .env | cut -d= -f2)" \
  -H 'content-type: application/json' -d '{"text": "Hello from Compose"}'
```

Compose runs the image the way Fly will: a read-only filesystem, no Linux capabilities, a named volume at
`/storage`. `docker compose down -v` deletes the database with the volume. Port 8080 taken? Set `APP_PORT`.

## Deploy to Fly.io

### 1. Install flyctl and sign in

```sh
brew install flyctl                   # macOS; Linux and WSL: curl -L https://fly.io/install.sh | sh
fly auth signup                       # or: fly auth login
```

::: tip Without a payment method
An organization with no card on file can still deploy, but its Machines stop after 5 minutes and it can run
at most 3 of them. Add a card in the dashboard before relying on the app.
:::

### 2. Create the app

From `examples/fly` (or your copy of it):

```sh
fly launch --no-deploy --copy-config --name <your-app>
```

`--copy-config` keeps this `fly.toml` and writes the app name into it; `--no-deploy` creates the app without
building anything yet. The name becomes `https://<your-app>.fly.dev` and must be unique on Fly.

### 3. Set the API key

```sh
API_KEY=$(openssl rand -hex 32) && echo "$API_KEY"      # keep it: you need it to write notes
fly secrets set --stage API_KEY="$API_KEY"
```

Secrets are encrypted and reach the Machine as environment variables. `--stage` saves the secret without
restarting anything: the first deploy picks it up.

### 4. Deploy

```sh
fly deploy
```

Fly builds the image on its own builder, creates the 1 GB volume `storage` in the `primary_region`, starts
**one** Machine with the volume mounted at `/storage`, and waits until `/up` passes. Then:

```sh
fly status                  # the Machine and its health check
fly volumes list            # the volume and the Machine it is attached to
fly logs                    # "Schema applied to /storage/app.sqlite", then FrankenPHP's own log
```

### 5. Try it

```sh
curl https://<your-app>.fly.dev/up
curl -X POST https://<your-app>.fly.dev/notes \
  -H "authorization: Bearer $API_KEY" \
  -H 'content-type: application/json' -d '{"text": "Hello from Fly"}'
curl https://<your-app>.fly.dev/notes
```

Every later change ships with `fly deploy`.

## `fly.toml` {#fly-toml}

| Setting | Why |
|---|---|
| `primary_region` | Where the Machine and its volume live. `fly platform regions` lists them. |
| `[env]` | Settings that aren't secret: `APP_DEBUG=false`, `DB_PATH`. Secrets never go here. |
| `internal_port = 8080` | The port FrankenPHP listens on. Fly terminates TLS on 443 and forwards plain HTTP to it. |
| `force_https` | Plain-HTTP requests are redirected to HTTPS. |
| `auto_stop_machines = "stop"`, `auto_start_machines`, `min_machines_running = 0` | No traffic, no running Machine (and no bill for CPU); the next request starts it, which adds a second or two. Set `min_machines_running = 1` to keep it warm. |
| `concurrency` `type = "requests"` | The proxy balances on requests in flight, the right measure for an HTTP API. |
| `[[http_service.checks]]` on `/up` | A deploy only succeeds, and the proxy only routes to the Machine, while this answers `2xx`. Since `/up` queries the database, a missing or unwritable volume fails the deploy instead of the first user. |
| `[mounts]` | The volume `storage` at `/storage`. It survives deploys and restarts; the Machine's own disk doesn't. |
| `[[vm]]` | `shared-cpu-1x` with 512 MB is plenty to start; `fly scale vm` and `fly scale memory` change it. |

## One Machine, on purpose

A Fly volume belongs to one Machine on one host and isn't replicated. That is why `fly deploy` creates a
single Machine for an app with a volume, and why this app must stay at one:

- **Don't `fly scale count 2`.** The second Machine gets a new, empty volume, so each Machine would answer
  with a different database.
- **A deploy has a short outage.** The one Machine is replaced; `bluegreen` and `canary` deploys aren't
  allowed with volumes.
- **Scale up, not out.** One SQLite file on local NVMe serves a lot of traffic; give the Machine more CPU or
  memory first.
- **A host failure takes the app down** until the host is back or you restore a snapshot elsewhere.

When the app needs several Machines or regions, move the data to a server database: Fly's
[Managed Postgres](https://fly.io/docs/mpg/) (`fly mpg create`, then `fly mpg attach`) and the
[PostgreSQL driver](/database/) of `plumberphp/database`.

## Backups

Fly snapshots every volume daily and keeps each snapshot 5 days (`snapshot_retention` in `[mounts]`, up to 60):

```sh
fly volumes list                              # the volume ID, vol_…
fly volumes snapshots list <volume-id>
fly volumes snapshots create <volume-id>      # one now, e.g. before a risky deploy
fly volumes create storage --snapshot-id <snapshot-id> --region <region>   # restore into a new volume
```

Snapshots are taken at the block level, once a day, so they aren't a complete backup: they can miss the latest
writes. For continuous, off-site copies of the SQLite file, run [Litestream](https://litestream.io) beside the app.

## Troubleshooting

| Symptom | Look at |
|---|---|
| The deploy hangs on the health check | `fly checks list` and `fly logs`: `/up` needs the volume mounted at `/storage` and writable. |
| `The app is not listening on the expected address` | FrankenPHP must listen on `0.0.0.0` at `internal_port` (8080 in this image). |
| `401` on `POST /notes` | The header is `Authorization: Bearer <key>`; `fly secrets list` shows whether `API_KEY` is set (not its value). |
| An empty database after scaling | A second Machine has a volume of its own; `fly scale count 1` and see [One Machine, on purpose](#one-machine-on-purpose). |

`fly ssh console` opens a shell on the Machine, e.g. `fly ssh console -C "ls -l /storage"`.
