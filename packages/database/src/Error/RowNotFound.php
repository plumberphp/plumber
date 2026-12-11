<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

use JsonSerializable;

/**
 * The query, for logs and debugging. Its parameters may be secrets (a token, an email): never show them to a client.
 * json_encode() leaves them out, for an Err that is encoded as it is.
 */
final readonly class RowNotFound implements JsonSerializable
{
    /**
     * @param array<array-key, mixed> $params as given to the query
     */
    public function __construct(
        public string $sql,
        #[\SensitiveParameter]
        public array $params,
    ) {}

    /**
     * Without $params, which may be secrets.
     *
     * @return array{sql: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['sql' => $this->sql];
    }
}
