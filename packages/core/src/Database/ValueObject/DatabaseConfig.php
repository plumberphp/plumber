<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\ValueObject;

use NandorDudas\Plumber\Database\Error\MissingSetting;
use NandorDudas\Result\Result;
use PDO;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

final readonly class DatabaseConfig
{
    /**
     * @param array<int, mixed> $options PDO attributes, merged over the defaults
     */
    public function __construct(
        public string $dsn,
        public ?string $username = null,
        #[\SensitiveParameter]
        public ?string $password = null,
        public array $options = [],
    ) {}

    /**
     * MySQL settings from the environment. An empty password is allowed; a missing one isn't.
     *
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @return Result<self, MissingSetting>
     */
    public static function mysqlFromEnvironment(?array $env = null): Result
    {
        $env ??= getenv();
        foreach (['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            if (!array_key_exists($name, $env)) {
                return err(new MissingSetting($name));
            }
        }

        return ok(
            new self(
                dsn: sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $env['DB_HOST'] ?? 'localhost',
                    (int) ($env['DB_PORT'] ?? 3306),
                    $env['DB_DATABASE'],
                    $env['DB_CHARSET'] ?? 'utf8mb4',
                ),
                username: $env['DB_USERNAME'],
                password: $env['DB_PASSWORD'],
                options: [PDO::ATTR_TIMEOUT => 10],
            ),
        );
    }

    public static function sqliteInMemory(): self
    {
        return new self('sqlite::memory:');
    }
}
