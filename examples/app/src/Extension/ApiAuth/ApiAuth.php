<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth;

use App\Extension\ApiAuth\ValueObject\ApiKeys;
use Plumber\{App, Contract\ExtensionInterface as Extension};

/**
 * API keys with scopes. Binds the keys; the app then puts Authenticate on a group and RequireScope on its routes:
 *
 *     $app->extend(new ApiAuth(ApiKeys::parse((string) getenv('API_KEYS'))));
 *     $app->group('/v1', $routes, middleware: [Authenticate::class]);
 */
final readonly class ApiAuth implements Extension
{
    public function __construct(
        private ApiKeys $keys,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        $app->container->instance(ApiKeys::class, $this->keys);
    }
}
