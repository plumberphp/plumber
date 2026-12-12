<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Routed;

use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Server\MiddlewareInterface;

final class OrderController
{
    #[Route(Method::Get, '/orders')]
    public function index(): array
    {
        return [];
    }

    #[Route(Method::Get, '/orders/{id}', name: 'orders.show', middleware: [AuthMiddleware::class])]
    public function show(int $id): array
    {
        return [$id];
    }
}
