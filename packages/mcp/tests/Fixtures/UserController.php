<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Mcp\Tests\Fixtures;

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ServerRequestInterface;

final readonly class UserController
{
    public function __construct(
        private Greeter $greeter,
    ) {}

    /**
     * @return array{id: int, greeting: string}
     */
    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): array
    {
        return ['id' => $id, 'greeting' => $this->greeter->greet("user {$id}")];
    }

    /**
     * @return array<array-key, mixed>
     */
    #[Route(Method::Post, '/users')]
    public function store(ServerRequestInterface $request): array
    {
        return (array) $request->getParsedBody();
    }
}
