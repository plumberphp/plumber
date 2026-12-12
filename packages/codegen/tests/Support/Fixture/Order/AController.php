<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Order;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

final class AController
{
    #[Route(Method::Get, '/users/{id}/posts')]
    public function posts(): void {}

    #[Route(Method::Get, '/users/{id}')]
    public function show(): void {}
}
