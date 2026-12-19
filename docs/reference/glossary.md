---
description: "The words Plumber PHP's docs use for each concept: handler, package, extension, module, worker, expected failure, defect and the rest."
---

# Glossary

The docs use one word for each concept.

- **Handler**: What a route runs: a closure, or a controller method. A PSR-15 request handler is called "the next handler". See [Handlers](/guide/handlers).
- **Handler constants**: The constants `plumberphp/codegen` generates for each route handler, so a route names its controller method without a string. See [Codegen](/codegen/).
- **Package**: A Composer package, `plumberphp/<name>`.
- **Extension**: An `ExtensionInterface` object passed to `$app->extend()`, which binds services and may add routes or middleware. The PHP kind is always "the PHP extension `ext-…`". See [Packages](/guide/packages).
- **Module**: A namespace of core, such as `Routing` or `Http\Message`. See [Architecture](/guide/architecture).
- **Feature**: An area of your app, such as orders or users, usually a folder of its own.
- **Cookbook, recipe, example app**: The cookbook is a set of recipes, each a solution to one problem. The example app is the showcase in `examples/app` that most recipes import code from.
- **`bootstrap.php`**: The composition root: where the app is built, services are bound, and routes and middleware are registered.
- **Classic mode**: One boot per request, as under php-fpm. `SapiRuntime` serves it.
- **Worker mode**: One boot, then many requests from the same process. Nothing built once may hold per-request state. See [Worker mode](/guide/worker-mode).
- **FrankenPHP worker, queue worker**: A FrankenPHP worker is a long-lived PHP process serving HTTP requests. A queue worker runs jobs from Redis or RabbitMQ.
- **Expected failure, defect**: An expected failure is a value, an `Err` in a `Result`: a missing row, a taken email. A defect is a thrown exception: a bug or a broken invariant. See [Error handling](/guide/error-handling).
- **Listener, subscriber**: A listener handles a PSR-14 event in-process ([Events](/events/)). A subscriber consumes an event from a RabbitMQ queue ([RabbitMQ](/rabbitmq/)).
