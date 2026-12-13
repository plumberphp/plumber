<?php

declare(strict_types=1);

namespace Bench;

use Psr\Http\Message\ServerRequestInterface;

final readonly class PlumberController
{
    public function __construct(
        private Greeter $greeter,
    ) {}

    /** @return array<string, mixed> */
    public function show(int $id): array
    {
        return ['id' => $id, 'greeting' => $this->greeter->greet("user {$id}")];
    }

    /** @return array<string, mixed> */
    public function create(ServerRequestInterface $request): array
    {
        /** @var array{name: string} $body */
        $body = $request->getParsedBody();

        return ['id' => 1, 'name' => $body['name'], 'greeting' => $this->greeter->greet($body['name'])];
    }
}
