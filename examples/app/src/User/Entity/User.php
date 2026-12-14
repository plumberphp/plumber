<?php

declare(strict_types=1);

namespace App\User\Entity;

use App\User\Enum\UserStatus;
use DateTimeImmutable;
use DateTimeInterface as DateTime;
use JsonSerializable;

final readonly class User implements JsonSerializable
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public DateTimeImmutable $createdAt,
        // Raised by every update: the ETag of /v1/users/{id}, compared on PATCH (If-Match). Not in the JSON.
        public int $version = 1,
        // Moved only by UserLifecycle. Not in the /users JSON either.
        public UserStatus $status = UserStatus::Active,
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
            'created_at' => $this->createdAt->format(DateTime::ATOM),
        ];
    }
}
