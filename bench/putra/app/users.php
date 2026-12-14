<?php

/**
 * What the three apps share, so that only the framework differs: the static user list (test 1) and saving a user
 * (test 2), the same SQL as the Go and Bun apps in Anton Putra's lesson 275.
 */

declare(strict_types=1);

final readonly class Users
{
    /** @var list<array{id: int, name: string, address: string, phone: string, image: string}> */
    public const array LIST = [
        ['id' => 1, 'name' => 'David D. Patton', 'address' => '1670 Stiles Street', 'phone' => '412-578-3857', 'image' => 'user.png'],
        ['id' => 2, 'name' => 'Gary E. Eaton', 'address' => '828 Collins Avenue', 'phone' => '614-866-1660', 'image' => 'user.png'],
        ['id' => 3, 'name' => 'John J. Fox', 'address' => '1895 Columbia Mine Road', 'phone' => '304-505-3622', 'image' => 'user.png'],
    ];

    private PDOStatement $insert;

    public function __construct(
        private PDO $pdo,
        private string $table,
    ) {
        // Prepared once per worker: the statement is reused by every request, never rebuilt from input.
        $this->insert = $pdo->prepare(
            "INSERT INTO {$table} (name, address, phone, image, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id",
        );
    }

    public static function connect(): PDO
    {
        return new PDO(
            (string) getenv('DB_DSN'),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
    }

    /**
     * @param mixed $input the decoded JSON body
     *
     * @return array<string, mixed>|null the saved user, or null when the input is not a user
     */
    public function save(mixed $input, string $framework): ?array
    {
        if (!is_array($input)) {
            return null;
        }

        $fields = [];
        foreach (['name' => 255, 'address' => 255, 'phone' => 15] as $field => $max) {
            $value = $input[$field] ?? null;
            if (!is_string($value) || $value === '' || mb_strlen($value) > $max) {
                return null;
            }

            $fields[$field] = $value;
        }

        $now = new DateTimeImmutable();
        $user = $fields + [
            'image' => sprintf('user-%s-%d.png', $framework, (int) $now->format('Uv')),
            'createdAt' => $now->format(DATE_RFC3339_EXTENDED),
            'updatedAt' => $now->format(DATE_RFC3339_EXTENDED),
        ];
        $this->insert->execute([...array_values($fields), $user['image'], $user['createdAt'], $user['updatedAt']]);
        $id = (int) $this->insert->fetchColumn();
        $this->insert->closeCursor();

        return ['id' => $id] + $user;
    }
}
