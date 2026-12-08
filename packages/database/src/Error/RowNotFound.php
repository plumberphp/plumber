<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Error;

/**
 * The query, for logs and debugging. Its parameters may be secrets (a token, an email): never show them to a client.
 */
final readonly class RowNotFound
{
    /**
     * @param array<array-key, mixed> $params as given to the query
     */
    public function __construct(
        public string $sql,
        #[\SensitiveParameter]
        public array $params,
    ) {}
}
