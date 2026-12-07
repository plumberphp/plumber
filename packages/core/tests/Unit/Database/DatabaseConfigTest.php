<?php

declare(strict_types=1);

use NandorDudas\Plumber\Database\Error\MissingSetting;
use NandorDudas\Plumber\Database\ValueObject\DatabaseConfig;

describe('DatabaseConfig', function (): void {
    it('builds an in-memory sqlite config', function (): void {
        $config = DatabaseConfig::sqliteInMemory();

        expect($config->dsn)->toBe('sqlite::memory:')
            ->and($config->username)->toBeNull()
            ->and($config->password)->toBeNull()
            ->and($config->options)->toBe([]);
    });

    it('holds the constructor values', function (): void {
        $config = new DatabaseConfig('pgsql:host=x', 'u', 'p', [PDO::ATTR_TIMEOUT => 3]);

        expect($config->dsn)->toBe('pgsql:host=x')
            ->and($config->username)->toBe('u')
            ->and($config->password)->toBe('p')
            ->and($config->options)->toBe([PDO::ATTR_TIMEOUT => 3]);
    });
});

describe('mysqlFromEnvironment()', function (): void {
    $required = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'secret'];

    it('builds the DSN from the full environment', function () use ($required): void {
        $result = DatabaseConfig::mysqlFromEnvironment($required + [
            'DB_HOST' => 'db.internal',
            'DB_PORT' => '3307',
            'DB_CHARSET' => 'latin1',
        ]);

        $config = $result->unwrap();
        expect($config->dsn)->toBe('mysql:host=db.internal;port=3307;dbname=app;charset=latin1')
            ->and($config->username)->toBe('root')
            ->and($config->password)->toBe('secret')
            ->and($config->options)->toBe([PDO::ATTR_TIMEOUT => 10]);
    });

    it('defaults host, port and charset', function () use ($required): void {
        expect(DatabaseConfig::mysqlFromEnvironment($required)->unwrap()->dsn)
            ->toBe('mysql:host=localhost;port=3306;dbname=app;charset=utf8mb4');
    });

    it('allows an empty password', function (): void {
        $config = DatabaseConfig::mysqlFromEnvironment([
            'DB_DATABASE' => 'app',
            'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '',
        ])->unwrap();

        expect($config->password)->toBe('');
    });

    it('reports the first missing required setting', function (string $missing) use ($required): void {
        $env = $required;
        unset($env[$missing]);

        $result = DatabaseConfig::mysqlFromEnvironment($env);

        expect($result->isErr())->toBeTrue()
            ->and($result->unwrapErr())->toBeInstanceOf(MissingSetting::class)
            ->and($result->unwrapErr()->name)->toBe($missing);
    })->with(['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);

    it('rejects a semicolon that would inject a DSN parameter', function (string $name) use ($required): void {
        expect(fn() => DatabaseConfig::mysqlFromEnvironment([...$required, $name => 'x;y=z']))
            ->toThrow(InvalidArgumentException::class, "{$name} must not contain \";\".");
    })->with(['DB_HOST', 'DB_DATABASE', 'DB_CHARSET']);

    it('reads getenv() when no environment is given', function () use ($required): void {
        $previous = getenv();
        foreach ($required as $name => $value) {
            putenv("{$name}={$value}");
        }

        try {
            expect(DatabaseConfig::mysqlFromEnvironment()->unwrap()->username)->toBe('root');
        } finally {
            foreach (array_keys($required) as $name) {
                isset($previous[$name]) ? putenv("{$name}={$previous[$name]}") : putenv($name);
            }
        }
    });
});
