<?php

declare(strict_types=1);

use Plumber\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\InvalidSetting;

use function Plumber\Result\gen;
use function Plumber\Result\ok;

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

/**
 * transactionWithRetry() of the "Deadlocks, serialization failures and a busy SQLite file" section.
 */
function databaseTransactionWithRetry(DatabaseInterface $db, callable $work, int $attempts = 3): Result
{
    for ($attempt = 1; ; ++$attempt) {
        try {
            return $db->transaction($work);
        } catch (PDOException $e) {
            $retry = in_array($e->getCode(), ['40001', '40P01'], true)
                || in_array($e->errorInfo[1] ?? null, [5, 6], true) && $e->getCode() === 'HY000';
            if (!$retry || $attempt >= $attempts) {
                throw $e;
            }

            usleep(random_int(10_000, 50_000) * $attempt);
        }
    }
}

describe('the documented retry of a deadlock or a busy SQLite file', function (): void {
    it('runs the work again after a serialization failure, and commits', function (): void {
        $db = new Database(new Sqlite());
        $db->execute('CREATE TABLE t (id INTEGER)')->unwrap();
        $runs = 0;

        $result = databaseTransactionWithRetry($db, function (DatabaseInterface $db) use (&$runs): Result {
            $db->execute('INSERT INTO t VALUES (1)')->unwrap();
            if (++$runs === 1) {
                $e = new PDOException('could not serialize access');
                new ReflectionProperty(Exception::class, 'code')->setValue($e, '40001');

                throw $e;
            }

            return ok($runs);
        });

        expect($result->unwrap())->toBe(2)
            ->and($db->fetchAll('SELECT id FROM t'))->toHaveCount(1); // the first attempt was rolled back
    });

    it('throws anything else at once, and gives up after the last attempt', function (): void {
        $db = new Database(new Sqlite());
        $runs = 0;
        $fail = function (string $sqlState) use (&$runs): callable {
            return function () use ($sqlState, &$runs): never {
                ++$runs;
                $e = new PDOException('failed');
                new ReflectionProperty(Exception::class, 'code')->setValue($e, $sqlState);

                throw $e;
            };
        };

        expect(fn(): Result => databaseTransactionWithRetry($db, $fail('42S02')))->toThrow(PDOException::class);
        expect($runs)->toBe(1);
        $runs = 0;
        expect(fn(): Result => databaseTransactionWithRetry($db, $fail('40P01'), attempts: 2))
            ->toThrow(PDOException::class);
        expect($runs)->toBe(2);
    });

    it('fails a SQLite transaction that read first at once, whatever the timeout, and retries it', function (): void {
        $path = sys_get_temp_dir() . '/plumber-busy-' . getmypid() . '.sqlite';
        $writer = new Database(new Sqlite($path, [PDO::ATTR_TIMEOUT => 5]));
        $reader = new Database(new Sqlite($path, [PDO::ATTR_TIMEOUT => 5]));
        try {
            $writer->execute('CREATE TABLE t (id INTEGER)')->unwrap();
            $readThenWrite = static function (DatabaseInterface $db): Result {
                $count = $db->fetchOne('SELECT COUNT(*) AS n FROM t')->unwrap()->int('n');

                return $db->execute('INSERT INTO t VALUES (?)', [$count + 10]);
            };
            $busy = null;
            $waited = 0.0;

            $writer->transaction(function (DatabaseInterface $db) use ($reader, $readThenWrite, &$busy, &$waited): Result {
                $db->execute('INSERT INTO t VALUES (1)')->unwrap();
                $start = hrtime(true);
                try {
                    (void) $reader->transaction($readThenWrite);
                } catch (PDOException $e) {
                    $busy = $e->errorInfo[1] ?? null;
                }
                $waited = (hrtime(true) - $start) / 1e9;

                return ok(null);
            })->unwrap();

            expect($busy)->toBe(5)
                ->and($waited)->toBeLessThan(1.0) // not the 5 s of PDO::ATTR_TIMEOUT
                ->and(databaseTransactionWithRetry($reader, $readThenWrite)->unwrap())->toBe(1);
        } finally {
            $writer->disconnect();
            $reader->disconnect();
            @unlink($path);
        }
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
