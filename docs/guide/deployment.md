---
description: "Build the starter's production image and deploy it to Fly.io: the image rules, the schema on a volume, secrets, fly.toml, the one-Machine rule, backups and troubleshooting."
---

# Deployment

[Fly.io](https://fly.io) runs your Docker image on Machines (small VMs) with HTTPS in front. This page takes the
notes API from [Getting started](/guide/getting-started) to `https://<your-app>.fly.dev`.

<ArchifyDiagram name="fly-deploy" title="The Fly.io example: one Machine, one volume" :height="380" />

Every file below is the real one from [`examples/starter`](https://github.com/plumberphp/plumber/tree/main/examples/starter):

<ProjectTree tree="starter" initial="examples/starter/fly.toml" />

## The app {#the-app}

`bootstrap.php` is the whole app. Each [worker](/guide/worker-mode) has its own connection to the same SQLite
file, and one connection writes at a time: a second writer waits up to 5 seconds, then its query throws and the
client gets a `500`. Keep write transactions short.

## The schema {#the-schema}

`docker/entrypoint.d/50-migrate.sh` applies `database/schema.sql` on **every start**, before FrankenPHP accepts
requests, so each statement must be safe to run again. It can't be Fly's `release_command`: that runs on a
temporary Machine without the volume.

## The image {#the-image}

One production stage on [`serversideup/php:8.5-frankenphp`](https://serversideup.net/open-source/docker-php/).
Keep these rules when you change it:

- FrankenPHP runs as `www-data` on port 8080, and the Caddy config sends every request to `worker.php`.
- Code and `vendor/` are root-owned and baked in (`--no-dev`, authoritative classmap, Composer removed). Opcache
  doesn't recheck timestamps, so **a code change means a new image**.
- `/storage` is the only place the app writes. Fly mounts a new volume owned by root, so `docker/start.sh` starts
  as root, hands `/storage` to `www-data` and drops root before any PHP runs.
- Secrets reach the container as environment variables, never in the image or `fly.toml`. `TRUSTED_PROXY=off`
  takes the client address from the TCP peer: behind a proxy, set the preset for it.
- The build strips the FrankenPHP binary's port-binding capability. Keep that step: with the capability, the binary
  can't start under `no-new-privileges`.
- Caddy refuses a body over `PHP_POST_MAX_SIZE` (1 MB) with a 413 before PHP reads it
  (`docker/caddy/request-body.caddyfile`), and an uploaded file may not exceed `PHP_UPLOAD_MAX_FILE_SIZE`: raise both
  together, in the `Dockerfile`'s `ENV` or with `[env]` in `fly.toml`.
- While [slow clients](/guide/worker-mode#slow-clients) hold threads, FrankenPHP adds more, about 2 MB each plus the
  body it holds, up to `max_threads`. The `Dockerfile`'s `CMD` sets 64, or one more than FrankenPHP's 2 per CPU on a
  host with 32 CPUs or more, since it won't start with fewer. `FRANKENPHP_CONFIG` in `[env]` replaces that.

## Run it locally {#run-it-locally}

```sh
cp .env.example .env            # then set API_KEY: openssl rand -hex 32
docker compose up --build --wait
curl localhost:8080/up
```

Compose runs the image read-only with a volume at `/storage`, as Fly does. It also drops every capability but the
three `start.sh` needs, sets `no-new-privileges` and publishes the port on `127.0.0.1` only.
`docker compose logs app` shows why a start failed; `docker compose down -v` deletes the database.

## Deploy to Fly.io

```sh
brew install flyctl && fly auth signup            # Linux: curl -L https://fly.io/install.sh | sh
fly launch --no-deploy --copy-config --name <your-app>
API_KEY=$(openssl rand -hex 32) && echo "$API_KEY"   # keep it: you need it to write notes
fly secrets set --stage API_KEY="$API_KEY"
fly deploy
```

`--copy-config` keeps this `fly.toml`. `fly deploy` builds the image, creates the 1 GB volume `storage`, starts
**one** Machine with it at `/storage`, and waits until `/up` passes. Read
[Fly's pricing](https://fly.io/docs/about/pricing/) first: its allowance changes.

### `fly.toml` {#fly-toml}

Its comments explain each setting. The check on `/up` queries the database, so a database that can't be opened
fails the deploy instead of the first user. `[mounts]` is the volume: it survives deploys, the Machine's disk
doesn't.

## One Machine, on purpose

A Fly volume belongs to one Machine and isn't replicated. Don't `fly scale count 2`: the second Machine gets an
empty volume and answers with a different database. A deploy has a short outage. Scale up, not out, and when you
need several Machines move the data to a server database ([Database](/database/)).

Fly snapshots the volume daily and keeps each for 5 days; take one before a risky deploy with
`fly volumes snapshots create <volume-id>`. For continuous copies, run [Litestream](https://litestream.io) beside
the app.

## Troubleshooting

`fly logs` shows why a deploy hangs on the health check, often a volume that isn't mounted at `/storage`.
`fly ssh console` opens a shell on the Machine.
