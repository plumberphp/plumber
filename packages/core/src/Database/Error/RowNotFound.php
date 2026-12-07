<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

final readonly class RowNotFound
{
    /**
     * @param array<array-key, scalar|null> $params
     */
    public function __construct(
        public string $sql,
        public array $params,
    ) {}
}
