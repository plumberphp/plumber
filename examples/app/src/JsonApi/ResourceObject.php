<?php

declare(strict_types=1);

namespace App\JsonApi;

use JsonSerializable;
use Override;

/**
 * One resource as JSON:API writes it: {"type", "id", "attributes", "links": {"self"}}. The id is a string on the wire.
 */
final readonly class ResourceObject implements JsonSerializable
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public string $type,
        public string $id,
        public array $attributes,
        public string $self,
    ) {}

    /**
     * @return array{type: string, id: string, attributes: array<string, mixed>, links: array{self: string}}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'attributes' => $this->attributes,
            'links' => ['self' => $this->self],
        ];
    }
}
