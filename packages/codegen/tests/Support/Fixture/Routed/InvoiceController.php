<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Routed;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;

final class InvoiceController
{
    #[Route([Method::Get, Method::Head], '/invoices/{id}')]
    public function show(int $id): array
    {
        return [$id];
    }
}
