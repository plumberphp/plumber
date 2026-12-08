<?php

declare(strict_types=1);

namespace Plumber\Contract;

use Plumber\App;

/**
 * A package's way into an app: register() binds its services in `$app->container`, and may add middleware or
 * routes. `$app->extend(...)` calls it once, at boot, before the first request.
 */
interface ExtensionInterface
{
    public function register(App $app): void;
}
