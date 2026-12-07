<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support;

use Override;
use Psr\Container\ContainerInterface;

/** A PSR-11 container over a map that counts get() calls. */
final class ArrayContainer implements ContainerInterface
{
    public int $gets = 0;

    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(
        private readonly array $entries = [],
    ) {}

    #[Override]
    public function get(string $id): mixed
    {
        ++$this->gets;

        return $this->entries[$id] ?? throw new \RuntimeException("No entry {$id}.");
    }

    #[Override]
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }
}
