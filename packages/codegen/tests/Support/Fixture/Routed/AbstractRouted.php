<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Routed;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

/** Abstract: never registered, whatever its attributes. */
abstract class AbstractRouted
{
    #[Route(Method::Get, '/x')]
    public function x(): void {}
}
