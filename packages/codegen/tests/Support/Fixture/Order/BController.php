<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Order;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

final class BController
{
    #[Route(Method::Get, '/users/me')]
    public function me(): void {}
}
