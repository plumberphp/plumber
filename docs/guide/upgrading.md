---
description: "Upgrade notes for every Plumber PHP release, newest first: 0.7, 0.6, 0.5, 0.4 and the move to plumberphp/*."
---

# Upgrading

## Upgrading to 0.7

The Result library moved to the plumberphp organization: `nandordudas/result-php` ^1 is now
`plumberphp/result-php` ^2.0, and `NandorDudas\Result` is `Plumber\Result`. The commands are under
[Upgrading to plumberphp/*](#upgrading-to-plumberphp). The database package closes two gaps around locks and
keeps values out of encoded errors.

| 0.6 | 0.7 |
| --- | --- |
| `nandordudas/result-php` ^1, `NandorDudas\Result\…` | `plumberphp/result-php` ^2.0, `Plumber\Result\…` |
| `disconnect()` inside `lock()` released the lock while the work went on | throws `LogicException`, as inside `transaction()` |
| a lock inside `transaction()` whose release failed dropped the connection, and the rest of the work ran outside the transaction | the connection is kept until the outermost transaction or lock ends, then dropped |
| `json_encode()` of `RowNotFound` or `ConstraintViolation` included the parameters or the driver's message | `{"sql": …}` and `{"sqlState": …, "driverCode": …}` only |

New: `$app->outerMiddleware()` for middleware that must see every response, error responses included
([Middleware](/guide/middleware)), and `ConstraintViolation::$driverCode`, which tells a duplicate key from a
missing parent row on MySQL ([Errors and defects](/database/errors#errors-and-defects)).

## Upgrading to 0.6

Every package now refuses input it used to accept silently: a mistake fails at registration or construction with
a message that says how to fix it, instead of misbehaving on the first request.

| 0.5 | 0.6 |
| --- | --- |
| `Plumber\Database\Parameters`, `Plumber\Database\Rows` | `Plumber\Database\Internal\…`, not public API: type against `RowsInterface` |
| Postgres: `DB_SSL_CA` / `sslRootCert:` without `DB_SSLMODE` left the mode to libpq (`prefer`, unverified) | verifies the server and its host name (`verify-full`) |
| `disconnect()` inside `transaction()` let the rest of the work run outside it | throws `LogicException` |
| `transaction()` returned `Ok` after PostgreSQL had rolled the data back | returns an `Err` |
| a malformed route (`{id`, `{}`, `{1a}`, a non-ASCII static path) registered and never matched, or failed per request | throws at registration |
| a handler returning a `Result` sent its value as `200` JSON, an `Err` included | throws: match the `Result` into a response |
| `new SapiEmitter(chunkSize: 0)` dropped the body | throws at construction |
| `$events->listen()` accepted a string that is neither a class nor a callable, or a malformed array | throws at `listen()`; `[Foo::class, 'staticMethod']` is called statically |
| `new FrankenPhpWorkerRuntime(maxRequests: -1)` meant no limit | throws: `0` means no limit |
| `plumber-mcp --unknown` was read as the bootstrap path; `send_request` took a URI without a leading `/` | both refused with an error |

## Upgrading to 0.5

The database drivers are ready for production: TLS with a verified server certificate, a connect
timeout that custom options keep, and a password nothing can read back. See the
[production checklist](/database/production#production-checklist).

| 0.4 | 0.5 |
| --- | --- |
| `$driver->password` (`MySql`, `Postgres`) | not readable: held in a `SensitiveParameterValue` |
| `$driver->options` defaults to `[PDO::ATTR_TIMEOUT => 10]`; passing `options` dropped the timeout | defaults to `[]`; the 10-second timeout applies unless `options` sets one. `$driver->attributes` is what PDO gets |
| no TLS settings | `DB_SSL_CA` / `sslCa:` (MySQL); `DB_SSL_CA` / `sslRootCert:` alone verify the server and its host name (`verify-full`), `DB_SSLMODE` / `sslMode:` choose another mode (PostgreSQL) |
| a query after a lost connection inside `transaction()` / `lock()` reconnected (fixed in 0.4.1) | fails on the dead connection until the work returns |

## Upgrading to 0.4

Events left core for [`plumberphp/events`](/events/); core gained `$app->extend()`.

| 0.3 | 0.4 |
| --- | --- |
| events built in | `composer require plumberphp/events` |
| `Plumber\Event\EventDispatcher`, `ListenerProvider` | `Plumber\Events\EventDispatcher`, `ListenerProvider` |
| `$app->listen(Event::class, Listener::class)` | `$app->extend($events = new Events());` once, then `$events->listen(Event::class, Listener::class)` |
| `EventDispatcherInterface` bound by `new App()` | bound by the `Events` extension; without it, unbound |

## Upgrading to plumberphp/*

0.3 renamed the packages and the namespace; the API is unchanged.

| Before | Now |
| --- | --- |
| `nandordudas/plumber-php` | `plumberphp/core` |
| `nandordudas/plumber-database` | `plumberphp/database` |
| `nandordudas/plumber-frankenphp` | `plumberphp/frankenphp` |
| `nandordudas/plumber-mcp` | `plumberphp/mcp` |
| `NandorDudas\Plumber\…` | `Plumber\…` |

```sh
composer remove nandordudas/plumber-php nandordudas/plumber-database nandordudas/plumber-frankenphp
composer require plumberphp/core plumberphp/database plumberphp/frankenphp
grep -rl 'NandorDudas\\Plumber\\' src bootstrap.php public | xargs perl -pi -e 's/NandorDudas\\Plumber\\/Plumber\\/g'
```

The Result library moved too: `nandordudas/result-php` is now `plumberphp/result-php` (^2.0) and its namespace
`NandorDudas\Result` is `Plumber\Result`.

```sh
composer remove nandordudas/result-php
composer require plumberphp/result-php:^2.0
grep -rl 'NandorDudas\\Result\\' src bootstrap.php public | xargs perl -pi -e 's/NandorDudas\\Result\\/Plumber\\Result\\/g'
```

For 0.1 to 0.2 (database and the worker runtime leaving core), see the
[0.2 docs](https://github.com/plumberphp/plumber/blob/v0.2.1/docs/guide/packages.md#upgrading-from-0-1).
