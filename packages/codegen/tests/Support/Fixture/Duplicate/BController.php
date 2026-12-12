<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Duplicate;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

final class BController
{
    #[Route(Method::Get, '/orders')]
    public function index(): array
    {
        return [];
    }
}
