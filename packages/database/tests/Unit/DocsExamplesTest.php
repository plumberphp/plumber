<?php

declare(strict_types=1);

use NandorDudas\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\InvalidSetting;

use function NandorDudas\Result\gen;
use function NandorDudas\Result\ok;

// The SQLite examples of the Transactions and Long-lived workers sections of docs/index.md, and the database
// examples of docs/reference/security.md and docs/guide/deployment.md in the root docs.

describe('the documented transaction examples', function (): void {
    it('chains statements with andThen(): a CHECK violation rolls both back, a transfer commits', function (): void {
        $db = new Database(new Sqlite());
        $db->execute('CREATE TABLE accounts (id INTEGER PRIMARY KEY, balance INTEGER NOT NULL CHECK (balance >= 0))')
            ->unwrap();
        $db->execute('INSERT INTO accounts (id, balance) VALUES (1, 100), (2, 0)')->unwrap();

        $transfer = static fn(int $amount): Result => $db->transaction(
            static fn(DatabaseInterface $db): Result => $db
                ->execute('UPDATE accounts SET balance = balance - :amount WHERE id = 1', ['amount' => $amount])
                ->mapErr(static fn(ConstraintViolation $_): string => 'insufficient funds')
                ->andThen(static fn(): Result => $db->execute(
                    'UPDATE accounts SET balance = balance + :amount WHERE id = 2',
                    ['amount' => $amount],
                )),
        );
        $balances = static fn(): array => array_map(
            static fn($row): int => $row->int('balance'),
            $db->fetchAll('SELECT balance FROM accounts ORDER BY id'),
        );

        expect($transfer(30)->isOk())->toBeTrue()
            ->and($balances())->toBe([70, 30])
            ->and($transfer(500)->unwrapErr())->toBe('insufficient funds')
            ->and($balances())->toBe([70, 30]);
    });

    it('undoes the first insert of a gen() when the second breaks a foreign key', function (): void {
        $db = new Database(new Sqlite());
        $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE)')->unwrap();
        $db->execute('CREATE TABLE teams (id INTEGER PRIMARY KEY)')->unwrap();
        $db->execute(
            'CREATE TABLE memberships (user_id INTEGER NOT NULL REFERENCES users (id), team_id INTEGER NOT NULL REFERENCES teams (id))',
        )->unwrap();

        $result = $db->transaction(static fn(DatabaseInterface $db): Result => gen(
            static function () use ($db): Generator {
                $id = yield from $db
                    ->execute('INSERT INTO users (email) VALUES (:email)', ['email' => 'a@b.c'])
                    ->map(static fn(): int => (int) $db->lastInsertId())
                    ->bind();

                yield from $db
                    ->execute('INSERT INTO memberships (user_id, team_id) VALUES (:user, :team)', ['user' => $id, 'team' => 42])
                    ->mapErr(static fn(ConstraintViolation $_): string => 'team not found')
                    ->bind();

                return ok($id);
            },
        ));

        expect($result->unwrapErr())->toBe('team not found')
            ->and($db->fetchAll('SELECT * FROM users'))->toBe([]);
    });
});

describe('the documented session state of a worker', function (): void {
    it('keeps a temporary table between requests, and loses it when the connection is replaced', function (): void {
        $db = new Database(new Sqlite());

        $db->execute('CREATE TEMP TABLE cart (item TEXT)')->unwrap();
        $db->execute("INSERT INTO cart VALUES ('book')")->unwrap();

        expect($db->fetchAll('SELECT * FROM cart'))->toHaveCount(1);

        $db->disconnect();

        expect(static fn() => $db->fetchAll('SELECT * FROM cart'))->toThrow(PDOException::class, 'no such table: cart');
    });
});

describe('the documented connection checks and limits', function (): void {
    it('names the variable, never its value, when a setting could add connection parameters', function (): void {
        $error = MySql::fromEnvironment([
            'DB_HOST' => 'db;sslmode=disable',
            'DB_DATABASE' => 'app',
            'DB_USERNAME' => 'app',
            'DB_PASSWORD' => 'secret',
        ])->unwrapErr();

        expect($error)
            ->toBeInstanceOf(InvalidSetting::class)
            ->and($error->message)
            ->toBe('The DB_HOST environment variable must not contain ";" or NUL bytes.');
    });

    it('makes a second writer wait for PDO::ATTR_TIMEOUT, then throws "database is locked"', function (): void {
        $file = tempnam(sys_get_temp_dir(), 'plumber-lock-');
        expect($file)->toBeString();

        try {
            $holder = new PDO("sqlite:{$file}");
            $holder->exec('CREATE TABLE notes (text TEXT)');
            $holder->exec('BEGIN IMMEDIATE');
            $db = new Database(new Sqlite($file, [PDO::ATTR_TIMEOUT => 1]));

            $start = hrtime(true);
            expect(static fn() => $db->execute('INSERT INTO notes (text) VALUES (:text)', ['text' => 'x']))->toThrow(
                PDOException::class,
                'database is locked',
            );

            expect((hrtime(true) - $start) / 1e9)->toBeGreaterThan(0.9);
        } finally {
            unset($holder, $db);
            unlink($file);
        }
    });
});
