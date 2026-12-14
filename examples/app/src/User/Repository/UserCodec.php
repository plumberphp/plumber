<?php

declare(strict_types=1);

namespace App\User\Repository;

use App\User\Entity\User;
use App\User\Enum\UserStatus;
use DateTimeImmutable;

/**
 * A User as the plain array a JSON cache keeps (version and status included, unlike the API's JSON).
 */
final class UserCodec
{
    /**
     * @return array{id: int, name: string, email: string, created_at: string, version: int, status: string}
     */
    public static function toArray(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'created_at' => $user->createdAt->format(DATE_ATOM),
            'version' => $user->version,
            'status' => $user->status->value,
        ];
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<User>|null null when any row is malformed
     */
    public static function toUsers(array $rows): ?array
    {
        $users = [];
        // @mago-expect analysis:mixed-assignment
        foreach ($rows as $row) {
            $user = is_array($row) ? self::toUser($row) : null;
            if ($user === null) {
                return null;
            }
            $users[] = $user;
        }

        return $users;
    }

    /**
     * @param array<mixed> $data
     */
    // @mago-expect analysis:mixed-assignment
    public static function toUser(array $data): ?User
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $email = $data['email'] ?? null;
        $createdAt = $data['created_at'] ?? null;
        $version = $data['version'] ?? null;
        $status = is_string($data['status'] ?? null) ? UserStatus::tryFrom($data['status']) : null;

        if (
            !is_int($id)
            || !is_string($name)
            || !is_string($email)
            || !is_string($createdAt)
            || !is_int($version)
            || $status === null
        ) {
            return null; // a malformed entry (old shape after a deploy) is a miss, not an error
        }

        return new User($id, $name, $email, new DateTimeImmutable($createdAt), $version, $status);
    }
}
