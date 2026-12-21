# Plumber PHP starter

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/starter)](https://packagist.org/packages/plumberphp/starter)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/starter)](https://packagist.org/packages/plumberphp/starter/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/starter/php)](https://packagist.org/packages/plumberphp/starter)
[![License](https://img.shields.io/packagist/l/plumberphp/starter)](LICENSE)

A small JSON API to start from, on [Plumber PHP](https://plumberphp.dev): notes in SQLite, served by a FrankenPHP
worker in Docker, ready to deploy to [Fly.io](https://fly.io).

```sh
composer create-project plumberphp/starter notes
cd notes
composer test                          # the Pest suite, in process: no server, no Docker
```

- `GET /up`: the health check; it answers only when the database does.
- `GET /notes`: every note. `POST /notes` with `Authorization: Bearer <API_KEY>` and `{"text": "…"}` adds one.
- `bootstrap.php` is the whole app: the container, the middleware and the routes. `worker.php` serves it as a
  FrankenPHP worker, `public/index.php` one boot per request (`php -S`).

## Run it

```sh
cp .env.example .env                   # then set API_KEY: openssl rand -hex 32
docker compose up --build --wait       # http://127.0.0.1:8080/up
```

Compose runs the image the way Fly does: a read-only filesystem, no Linux capabilities but the three
`docker/start.sh` needs to hand the volume to `www-data` before it drops root, and the database on a volume at
`/storage`. It refuses a body over 1 MB before PHP reads it, and lets FrankenPHP add threads (up to 64 on most
hosts) while slow uploads hold some: the `Dockerfile` says how to change either.

## Deploy it

```sh
fly launch --no-deploy --copy-config --name <your-app>
API_KEY=$(openssl rand -hex 32) && echo "$API_KEY"   # keep it: you need it to write notes
fly secrets set --stage API_KEY="$API_KEY"
fly deploy                                          # creates the volume, starts one Machine, waits for /up
```

The walkthrough, and why each file is the way it is: [Getting started](https://plumberphp.dev/guide/getting-started)
and [Deployment](https://plumberphp.dev/guide/deployment).

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`examples/starter`).
Issues and pull requests go there. MIT licensed.
