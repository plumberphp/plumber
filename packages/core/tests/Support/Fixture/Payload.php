<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture;

use JsonSerializable;
use Override;

final readonly class Payload implements JsonSerializable
{
    public function __construct(
        private int $id,
    ) {}

    /** @return array{id: int, kind: string} */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'kind' => 'payload'];
    }
}
