<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture;

final readonly class InvokableAction
{
    public function __construct(
        private Greeter $greeter,
    ) {}

    public function __invoke(int $id): string
    {
        return $this->greeter->greet("#{$id}");
    }
}
