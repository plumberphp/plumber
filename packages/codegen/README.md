# plumberphp/codegen

[![Tests](https://github.com/plumberphp/plumber/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/plumberphp/plumber/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/plumberphp/codegen)](https://packagist.org/packages/plumberphp/codegen)
[![Total downloads](https://img.shields.io/packagist/dt/plumberphp/codegen)](https://packagist.org/packages/plumberphp/codegen/stats)
[![PHP version](https://img.shields.io/packagist/dependency-v/plumberphp/codegen/php)](https://packagist.org/packages/plumberphp/codegen)
[![License](https://img.shields.io/packagist/l/plumberphp/codegen)](LICENSE)

Code generation for [Plumber PHP](https://plumberphp.dev). It turns every public method of a controller into a
constant holding its route handler, so an IDE completes and navigates it:

```sh
composer require --dev plumberphp/codegen
vendor/bin/plumber-codegen actions src/Http/Controller src/Generated 'App\Generated'
```

```php
use App\Generated\User;

$app->post('/users', User::store); // [UserController::class, 'store']
```

A second command compiles the `#[Route]` attributes into a registrar, so bootstrap does not name every controller.
`actions` needs PHP 8.5 and result-php only; `routes` reads core's attributes, so it needs `plumberphp/core` too:

```sh
vendor/bin/plumber-codegen routes src/Http src/Generated/routes.php
```

```php
(require __DIR__ . '/src/Generated/routes.php')($app);
```

Documentation: [Plumber PHP → Codegen](https://plumberphp.dev/codegen/). Agent skill: `skills/plumber-codegen`.

This is a read-only split of [plumberphp/plumber](https://github.com/plumberphp/plumber) (`packages/codegen`).
Issues and pull requests go there.
