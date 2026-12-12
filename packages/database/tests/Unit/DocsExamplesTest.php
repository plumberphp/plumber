<?php

declare(strict_types=1);

use Plumber\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\InvalidSetting;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Tests\Support\TimedDatabase;
use Plumber\Database\ValueObject\Row;
use DocsReservation\OrderBusy;
use DocsReservation\OrderNotFound;
use DocsReservation\OrderStatus;
use DocsReservation\OrderStock;
use DocsReservation\OutOfStock;
use DocsReservation\WrongStatus;

use function Plumber\Result\err;
use function Plumber\Result\gen;
use function Plumber\Result\ok;

// The SQLite examples of docs/ (index, query, transactions, example, production), and the
// database examples of docs/reference/security.md and docs/guide/deployment.md in the root docs. The repository
// sample runs in its skill variant (SkillExamplesTest); samples for MySQL or PostgreSQL only run in tests/Tls.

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

/**
 * insertUser() of the "A repository" section: INSERT … RETURNING, a violation turned into the Err.
 *
 * @return Result<int, ConstraintViolation>
 */
function databaseDocsInsertUser(DatabaseInterface $db, string $email): Result
{
    try {
        return ok($db
            ->fetchOne('INSERT INTO users (email) VALUES (?) RETURNING id', [$email])
            ->expect('RETURNING returns the inserted row')
            ->int('id'));
    } catch (PDOException $e) {
        return err(ConstraintViolation::from($e) ?? throw $e);
    }
}

describe('the documented quick start', function (): void {
    it('prints what its comments say, run as it is', function (): void {
        preg_match('/## Quick start.*?```php\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../docs/index.md'), $m);
        $code = (string) preg_replace(['/^<\?php\s*/', "/^require .*\$/m"], '', $m[1]);

        ob_start();
        eval($code);
        $out = (string) ob_get_clean();

        expect($out)->toStartWith("1\nAda\nbool(true)\n23000\nSQLSTATE[23000]")
            ->and($out)->toContain('UNIQUE constraint failed: users.email');
    });
});

describe('the documented query examples', function (): void {
    it('renames a repeated name with uniquePlaceholders(), taken from the docs as it is', function (): void {
        preg_match('/```php\n(\/\*\*\n \* For SQL you wrote.*?\n})\n/s', (string) file_get_contents(__DIR__ . '/../../docs/query.md'), $m);
        if (!function_exists('uniquePlaceholders')) {
            eval($m[1]);
        }

        [$sql, $params] = uniquePlaceholders(
            'SELECT :name AS a, :name AS b, :address AS c, :name AS d, CAST(1 AS INTEGER)::int AS e',
            ['name' => 'asd', 'address' => 'x'],
        );

        expect($sql)->toBe('SELECT :name AS a, :name_2 AS b, :address AS c, :name_3 AS d, CAST(1 AS INTEGER)::int AS e')
            ->and($params)->toBe(['name' => 'asd', 'address' => 'x', 'name_2' => 'asd', 'name_3' => 'asd']);

        $db = new Database(new Sqlite());
        $row = $db->fetchOne(...uniquePlaceholders('SELECT :name AS a, :name AS b, :address AS c', ['name' => 'asd', 'address' => 'x']))
            ->unwrap();

        expect($row->columns)->toBe(['a' => 'asd', 'b' => 'asd', 'c' => 'x']);
    });

    it('runs only the first of two statements on SQLite, and a schema file through exec()', function (): void {
        $schema = 'CREATE TABLE a (x INTEGER); CREATE TABLE b (x INTEGER)';
        $memory = new Database(new Sqlite());
        (void) $memory->execute($schema);
        $tables = static fn(Database $db): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            $db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"),
        );

        $path = sys_get_temp_dir() . '/plumber-schema-' . getmypid() . '.sqlite';
        $driver = new Sqlite($path);
        try {
            $driver->connect()->exec($schema);
            expect($tables($memory))->toBe(['a'])
                ->and($tables(new Database($driver)))->toBe(['a', 'b']);
        } finally {
            @unlink($path);
        }
    });

    it('reads a COUNT(*) as an int', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE users (status TEXT)');
        (void) $db->execute("INSERT INTO users VALUES ('active'), ('active'), ('banned')");

        $total = $db->fetchOne('SELECT COUNT(*) AS n FROM users WHERE status = ?', ['active'])
            ->expect('an aggregate always returns a row')
            ->int('n');

        expect($total)->toBe(2);
    });

    it('turns a violation of INSERT … RETURNING into Err(ConstraintViolation)', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE)');

        expect(databaseDocsInsertUser($db, 'ada@example.com')->unwrap())->toBe(1)
            ->and(databaseDocsInsertUser($db, 'ada@example.com')->unwrapErr())->toBeInstanceOf(ConstraintViolation::class);
    });

    it('times every statement through the TimedDatabase decorator, inside transactions and locks too', function (): void {
        $timed = [];
        $db = new TimedDatabase(new Database(new Sqlite()), static function (string $sql, float $ms) use (&$timed): void {
            $timed[] = $sql;
        });

        (void) $db->execute('CREATE TABLE t (id INTEGER)');
        $db->lock('job', static fn(DatabaseInterface $db): Result => $db->transaction(
            static fn(DatabaseInterface $db): Result => $db->execute('INSERT INTO t VALUES (1)'),
        ))->unwrap();
        (void) $db->fetchAll('SELECT id FROM t');

        expect($timed)->toBe(['CREATE TABLE t (id INTEGER)', 'INSERT INTO t VALUES (1)', 'SELECT id FROM t'])
            ->and($db->isConnected)->toBeTrue();
    });
});

describe('the documented transaction recipes', function (): void {
    it('undoes only the failed statement of a savepoint, and carries on', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE badges (user_id INTEGER, name TEXT, UNIQUE (user_id, name))');
        (void) $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, onboarded INTEGER NOT NULL DEFAULT 0)');
        (void) $db->execute('INSERT INTO users (id) VALUES (7)');
        $userId = 7;
        $onboard = static fn(): Result => $db->transaction(static function (DatabaseInterface $db) use ($userId): Result {
            (void) $db->execute('SAVEPOINT badge');
            $badge = $db->execute('INSERT INTO badges (user_id, name) VALUES (?, ?)', [$userId, 'early']);
            // a badge the user already has is fine: undo that insert only, and carry on
            (void) $db->execute($badge->isOk() ? 'RELEASE SAVEPOINT badge' : 'ROLLBACK TO SAVEPOINT badge');

            return $db->execute('UPDATE users SET onboarded = 1 WHERE id = ?', [$userId]);
        });

        expect($onboard()->unwrap())->toBe(1)
            ->and($onboard()->unwrap())->toBe(1) // the second badge insert fails, the update still commits
            ->and($db->fetchAll('SELECT * FROM badges'))->toHaveCount(1);
    });

    it('claims each pending job once on SQLite, then answers RowNotFound', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute("CREATE TABLE jobs (id INTEGER PRIMARY KEY, payload TEXT, status TEXT NOT NULL DEFAULT 'pending')");
        (void) $db->execute("INSERT INTO jobs (payload) VALUES ('a'), ('b')");
        $claim = static fn(): Result => $db->fetchOne(<<<'SQL'
            UPDATE jobs SET status = 'running'
            WHERE id = (SELECT id FROM jobs WHERE status = 'pending' ORDER BY id LIMIT 1)
            RETURNING id, payload
            SQL);

        expect($claim()->unwrap()->string('payload'))->toBe('a')
            ->and($claim()->unwrap()->string('payload'))->toBe('b')
            ->and($claim()->unwrapErr())->toBeInstanceOf(RowNotFound::class);
    });
});

describe('the documented lock example', function (): void {
    it('runs the cleanup once, and skips it while another connection holds the lock', function (): void {
        $path = sys_get_temp_dir() . '/plumber-lock-' . getmypid() . '.sqlite';
        $db = new Database(new Sqlite($path));
        $other = new Database(new Sqlite($path));
        $now = '2026-01-02';
        try {
            (void) $db->execute('CREATE TABLE sessions (expires TEXT)');
            (void) $db->execute("INSERT INTO sessions VALUES ('2026-01-01'), ('2026-01-03')");
            $cleanup = static fn(Database $db): Result => $db->lock('nightly-report', static fn(DatabaseInterface $db): Result => $db->transaction(
                static fn(DatabaseInterface $db): Result => $db->execute('DELETE FROM sessions WHERE expires < ?', [$now]),
            ), timeout: 0);

            $skipped = $other->lock('nightly-report', static fn(): Result => ok($cleanup($db)), timeout: 0)->unwrap();

            expect($skipped->unwrapErr())->toBeInstanceOf(LockNotAcquired::class)
                ->and($cleanup($db)->unwrap())->toBe(1);
        } finally {
            $db->disconnect();
            $other->disconnect();
            @unlink($path);
        }
    });
});

/**
 * The code blocks of the "Example: reserving an order's stock" section of docs/example.md, as they are written.
 * The classes are loaded once, into the DocsReservation namespace, with transactionWithRetry() from its own section.
 *
 * @return array{schema: list<string>, controller: string}
 */
function databaseDocsReservation(): array
{
    $retryDocs = (string) file_get_contents(__DIR__ . '/../../docs/transactions.md');
    $docs = (string) file_get_contents(__DIR__ . '/../../docs/example.md');
    if (!function_exists('transactionWithRetry')) {
        preg_match('/```php\n(use [^`]*?function transactionWithRetry.*?)```/s', $retryDocs, $retry);
        eval($retry[1]);
    }

    preg_match("/## Example: reserving an order's stock(.*?)(?:\n## |\z)/s", $docs, $section);
    preg_match_all('/```php\n(.*?)```/s', $section[1], $php);
    if (!class_exists(OrderStock::class)) {
        eval('namespace DocsReservation; ' . $php[1][0]);
    }

    preg_match('/```sql\n(.*?)```/s', $section[1], $schema);

    return [
        'schema' => array_values(array_filter(array_map('trim', explode(';', $schema[1])))),
        'controller' => 'namespace DocsReservation; use DateTimeImmutable; ' . $php[1][1],
    ];
}

describe('the documented order reservation', function (): void {
    beforeEach(function (): void {
        $this->path = sys_get_temp_dir() . '/plumber-reserve-' . getmypid() . '.sqlite';
        if (is_file($this->path)) {
            unlink($this->path);
        }
        $this->db = new Database(new Sqlite($this->path));
        $this->docs = databaseDocsReservation();
        foreach ($this->docs['schema'] as $statement) {
            (void) $this->db->execute($statement);
        }
        (void) $this->db->execute('INSERT INTO orders (id) VALUES (1), (2), (3), (4)');
        (void) $this->db->execute('INSERT INTO products (id, stock) VALUES (10, 5), (20, 1)');
        (void) $this->db->execute(
            'INSERT INTO order_lines VALUES (1, 10, 2), (1, 20, 1), (2, 10, 1), (2, 20, 1), (3, 10, 1), (4, 10, 1)',
        );
        $this->stock = new OrderStock($this->db);
        $this->until = new DateTimeImmutable('2026-01-01 12:15:00', new DateTimeZone('Europe/Budapest'));
        $this->stocks = fn(): array => array_map(
            static fn(Row $row): int => $row->int('stock'),
            $this->db->fetchAll('SELECT stock FROM products ORDER BY id'),
        );
        $this->order = fn(int $id): Row => $this->db
            ->fetchOne('SELECT status, reserved_until FROM orders WHERE id = ?', [$id])
            ->unwrap();
    });

    afterEach(function (): void {
        $this->db->disconnect();
        if (is_file($this->path)) {
            unlink($this->path);
        }
    });

    it('reserves every line until the given time, stored in UTC, and answers WrongStatus to a second try', function (): void {
        expect($this->stock->reserve(1, $this->until)->unwrap())->toBeNull()
            ->and(($this->stocks)())->toBe([3, 0])
            ->and(($this->order)(1)->columns)->toBe(['status' => 'reserved', 'reserved_until' => '2026-01-01 11:15:00'])
            ->and($this->stock->reserve(1, $this->until)->unwrapErr())->toEqual(new WrongStatus(1, OrderStatus::Reserved))
            ->and(($this->stocks)())->toBe([3, 0]);
    });

    it('rolls back the claim and the lines taken before a short one, saying what is left', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap(); // takes the last unit of product 20

        expect($this->stock->reserve(2, $this->until)->unwrapErr())->toEqual(new OutOfStock(20, 1, 0))
            ->and(($this->stocks)())->toBe([3, 0]) // product 10's unit came back
            ->and(($this->order)(2)->string('status'))->toBe('pending');
    });

    it('answers OrderNotFound for an order that does not exist', function (): void {
        expect($this->stock->reserve(99, $this->until)->unwrapErr())->toEqual(new OrderNotFound(99))
            ->and($this->stock->confirm(99)->unwrapErr())->toEqual(new OrderNotFound(99));
    });

    it('confirms a reserved order once, and nothing else', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();

        expect($this->stock->confirm(2)->unwrapErr())->toEqual(new WrongStatus(2, OrderStatus::Pending))
            ->and($this->stock->confirm(1)->unwrap())->toBeNull()
            ->and(($this->order)(1)->columns)->toBe(['status' => 'paid', 'reserved_until' => null])
            ->and($this->stock->confirm(1)->unwrapErr())->toEqual(new WrongStatus(1, OrderStatus::Paid))
            ->and($this->stock->release(1)->unwrapErr())->toEqual(new WrongStatus(1, OrderStatus::Paid))
            ->and(($this->stocks)())->toBe([3, 0]); // sold, not returned
    });

    it('returns the stock of a released order once, and refuses to confirm it afterwards', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();

        expect($this->stock->release(1)->unwrap())->toBeNull()
            ->and(($this->stocks)())->toBe([5, 1])
            ->and($this->stock->release(1)->unwrapErr())->toEqual(new WrongStatus(1, OrderStatus::Released))
            ->and(($this->stocks)())->toBe([5, 1])
            ->and($this->stock->confirm(1)->unwrapErr())->toEqual(new WrongStatus(1, OrderStatus::Released));
    });

    it('releases only the holds that ran out, and leaves paid orders alone', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();
        $this->stock->reserve(3, $this->until->modify('+1 hour'))->unwrap();
        $this->stock->reserve(4, $this->until)->unwrap();
        $this->stock->confirm(4)->unwrap();

        expect($this->stock->releaseExpired($this->until->modify('+1 minute')))->toBe(1)
            ->and(($this->order)(1)->string('status'))->toBe('released')
            ->and(($this->order)(3)->string('status'))->toBe('reserved')
            ->and(($this->order)(4)->string('status'))->toBe('paid')
            ->and(($this->stocks)())->toBe([3, 1]) // order 1's 2 + 1 came back; 3 and 4 hold one each
            ->and($this->stock->releaseExpired($this->until->modify('+1 minute')))->toBe(0);
    });

    it('answers OrderBusy without running the work while another connection holds the order', function (): void {
        $other = new Database(new Sqlite($this->path));
        $stock = new OrderStock($this->db, lockTimeout: 0);

        $busy = $other->lock('order-3', static fn(): Result => ok($stock->reserve(3, new DateTimeImmutable())))->unwrap();
        $skipped = $other->lock('order-3', static fn(): Result => ok($stock->releaseExpired(new DateTimeImmutable('2030-01-01'))));
        $other->disconnect();

        expect($busy->unwrapErr())->toEqual(new OrderBusy(3))
            ->and(($this->order)(3)->string('status'))->toBe('pending')
            ->and($skipped->unwrap())->toBe(0)
            ->and($stock->reserve(3, new DateTimeImmutable())->isOk())->toBeTrue(); // free again
    });

    it('answers the controller sample\'s status codes', function (): void {
        $stock = $this->stock;
        $answer = function (int $orderId) use ($stock): int {
            $status = 0;
            eval($this->docs['controller']);

            return $status;
        };
        (void) $this->db->execute('UPDATE products SET stock = 0 WHERE id = 10');

        expect($answer(99))->toBe(404)
            ->and($answer(1))->toBe(409); // out of stock
        (void) $this->db->execute('UPDATE products SET stock = 5 WHERE id = 10');
        expect($answer(3))->toBe(200)
            ->and($answer(3))->toBe(200); // sent again
        $stock->confirm(3)->unwrap();
        expect($answer(3))->toBe(409); // paid
    });
});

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
