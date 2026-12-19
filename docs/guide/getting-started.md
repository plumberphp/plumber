---
description: "Build a notes API on SQLite step by step from the starter project: the composition root, a database binding, middleware, a schema, handlers that map rows, and a passing test."
---

# Getting started

You build a small notes API on SQLite: a health check, a list, and a create endpoint behind an API key. It is the
project [`examples/starter`](https://github.com/plumberphp/plumber/tree/main/examples/starter), so every file below
is real and tested. It needs **PHP 8.5** with `ext-pdo_sqlite` and `ext-mbstring`.

## Install

```sh
composer create-project plumberphp/starter notes
cd notes
```

The starter requires `plumberphp/core`, `plumberphp/database` and `plumberphp/frankenphp` from Packagist.

::: details From a clone of the repository
To try an unreleased `main`, copy the starter out of a clone. The script puts the clone's `packages/` in the project
and adds a Composer path repository for them:

```sh
git clone https://github.com/plumberphp/plumber
plumber/bin/starter-against-packages.sh notes
cd notes && composer install
```

In a project of your own, add a path repository for the clone's `packages/*` and set `"minimum-stability": "dev"`
with `"prefer-stable": true`: without them Composer refuses the path packages.
:::

## The shape of the project

```
bootstrap.php        the composition root: builds the container and the app, returns the app
public/index.php     classic entry script: one boot per request (php-fpm, php -S)
worker.php           FrankenPHP worker entry script: one boot, many requests
database/schema.sql  the table
bin/migrate.php      applies the schema
tests/NotesTest.php  the tests
```

The Docker and Fly.io files are for [Deployment](/guide/deployment). `bootstrap.php` returns the configured `App`
and serves nothing. The entry scripts only `require` it and call `$app->run()`, so a test can `require` it too and
call `$app->handle()` without a server. Start this way from day one: [Worker mode](/guide/worker-mode) says why.

## The composition root

`bootstrap.php` starts with the classes it uses and Composer's autoloader:

<<< @/examples/starter/bootstrap.php#use{php}

A [container](/guide/container) builds your services and hands them to the code that asks for them by type.
`set()` registers a factory that runs once, on first use. Here it builds the `Database` on one SQLite file, at the
path in `DB_PATH`. For MySQL or PostgreSQL, swap the driver: [Database](/database/).

<<< @/examples/starter/bootstrap.php#container{php}

`App` holds the container, the router and the middleware list. `debug: true` adds the exception to error responses:
leave it off outside development. `JsonBodyParser` is [middleware](/guide/middleware), code that runs around every
request: it decodes a JSON body into `$request->getParsedBody()`. Without it a JSON body is not read.

<<< @/examples/starter/bootstrap.php#app{php}

## The schema

<<< @/examples/starter/database/schema.sql

`bin/migrate.php` creates the file and runs the schema through `Database::script()`. The Docker image runs it on
every start, which is why every statement is safe to run again. Apply it now. Give `DB_PATH` as an absolute path:
`php -S` runs the app from `public/`, so a relative one would put an empty database there.

```sh
export DB_PATH="$PWD/app.sqlite" API_KEY=$(openssl rand -hex 16)
php bin/migrate.php                                           # Schema applied to …/app.sqlite
```

## Read notes

A route is a method, a path and a handler. `GET /notes` reads from the database, so its handler asks for
`DatabaseInterface` by type, and the container passes it in:

<<< @/examples/starter/bootstrap.php#list{php}

`fetchAll()` returns a list of `Row` objects, and a handler can't return a `Row`: map each one to an array that
says what the client sees, with a typed getter per column. A handler that returns an array answers `200` with
JSON. [Handlers](/guide/handlers) has the rest of what a handler may take and return, and
[Routing](/guide/routing) the path syntax.

## Write a note

<<< @/examples/starter/bootstrap.php#create{php}

Read it top to bottom:

- The API key check throws `HttpException`, which becomes a JSON `401`. See [Error handling](/guide/error-handling).
- Bad input is an expected failure, so the handler returns a `422` itself. It does not throw.
- `execute()` returns a `Result`: `->expect()` says the insert has no constraint to break, and throws if that is
  ever wrong. `lastInsertId()` is the new row's id, an `int`.

## Serve it

`public/index.php` is the classic entry script:

<<< @/examples/starter/public/index.php

```sh
php -S 127.0.0.1:8080 -t public
curl -s -X POST localhost:8080/notes -H "Authorization: Bearer $API_KEY" \
  -H 'Content-Type: application/json' -d '{"text":"milk"}'   # {"id":1,"text":"milk"}
curl -s localhost:8080/notes                                  # [{"id":1,"text":"milk","created_at":"…"}]
```

Without the `Content-Type` header `JsonBodyParser` does not read the body, and the answer is a `422`.

## Test it

`$app->handle()` takes a request and returns a response, so a test needs no server. `starterApp()` in the test file
requires `bootstrap.php` with a fresh SQLite file and the schema:

<<< @/examples/starter/tests/NotesTest.php#first-test{php}

Run `composer test`. [Testing](/guide/testing) covers doubles and the rest.

## Where next

- Run it as a FrankenPHP worker, in Docker, and on Fly: [Deployment](/guide/deployment).
- Split the handlers into controllers and use cases: the
  [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) and the [cookbook](/cookbook/).
- Add events, queues or a cache: [Packages](/guide/packages).
