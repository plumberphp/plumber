<?php

declare(strict_types=1);

namespace App\User\Entity;

use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;

final readonly class User implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * @return array{id: int, name: string, email: string, created_at: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
        ];
    }
}
