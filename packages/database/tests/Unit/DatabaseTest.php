<?php

declare(strict_types=1);

use Plumber\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Database\Database;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Internal\Rows;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\ValueObject\Row;
use Plumber\Database\Tests\Support\ScriptedDriver;
use Plumber\Database\Tests\Support\ScriptedPdo;
use Plumber\Database\Tests\Support\SqliteLosingLike;

use function Plumber\Result\err;
use function Plumber\Result\ok;

function databaseMemoryDb(): Database
{
    $db = new Database(new Sqlite());
    $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, age INTEGER)')
        ->unwrap();

    return $db;
}

function databaseInjectPdo(Database $db, ?PDO $pdo): void
{
    new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);
}

function databaseCurrentPdo(Database $db): ?PDO
{
    return new ReflectionProperty(Database::class, 'pdo')->getValue($db);
}

/**
 * A users table holding 'dup', on a connection that aborts a transaction on a failed statement (PostgreSQL) or only
 * undoes that statement (MySQL, SQLite).
 *
 * @return array{Database, ScriptedPdo}
 */
function databaseUsersDb(bool $abortsTransaction): array
{
    $db = new Database(new Sqlite());
    $pdo = new ScriptedPdo();
    $pdo->abortsTransactionOnFailure = $abortsTransaction;
    databaseInjectPdo($db, $pdo);
    $db->execute('CREATE TABLE users (email TEXT NOT NULL UNIQUE)')->unwrap();
    $db->execute('INSERT INTO users (email) VALUES (?)', ['dup'])->unwrap();

    return [$db, $pdo];
}

/** Inserts 'first', then 'dup' again: the violation is recovered from, so the work still returns an Ok. */
function databaseRecoverFromDuplicate(Database $db): Result
{
    return $db
        ->execute('INSERT INTO users (email) VALUES (?)', ['first'])
        ->andThen(fn(): Result => $db->execute('INSERT INTO users (email) VALUES (?)', ['dup']))
        ->catch(ConstraintViolation::class, fn(): Result => ok(0));
}

/** @return list<string> */
function databaseEmails(Database $db): array
{
    return array_map(fn(Row $row): string => $row->string('email'), $db->fetchAll('SELECT email FROM users ORDER BY email'));
}

describe('connection lifecycle', function (): void {
    it('connects lazily and reports the state', function (): void {
        $db = new Database(new Sqlite());

        expect($db->isConnected)->toBeFalse();

        $db->connect();
        expect($db->isConnected)->toBeTrue();

        $pdo = databaseCurrentPdo($db);
        $db->connect(); // idempotent
        expect(databaseCurrentPdo($db))->toBe($pdo);

        $db->disconnect();
        expect($db->isConnected)->toBeFalse();
    });

    it('connects on the first query', function (): void {
        $db = new Database(new Sqlite());

        expect($db->fetchAll('SELECT 1 AS one'))->toHaveCount(1)
            ->and($db->isConnected)->toBeTrue();
    });

    it('disconnect is a no-op when never connected', function (): void {
        $db = new Database(new Sqlite());
        $db->disconnect();

        expect($db->isConnected)->toBeFalse();
    });

    it('rolls an open transaction back on disconnect', function (): void {
        $db = databaseMemoryDb();
        $pdo = databaseCurrentPdo($db);
        $pdo->beginTransaction();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['a@b.c'])->unwrap();

        $db->disconnect();

        expect($pdo->inTransaction())->toBeFalse()
            ->and($db->isConnected)->toBeFalse();
    });

    it('disconnects even when the rollback fails on a dead connection', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->beginTransaction();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);

        $db->disconnect();

        expect($db->isConnected)->toBeFalse();
    });

    it('lets driver options override the defaults, except exceptions', function (): void {
        $db = new Database(new Sqlite(options: [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
        ]));
        $db->connect();

        expect(databaseCurrentPdo($db)->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE))->toBe(PDO::FETCH_NUM)
            ->and(databaseCurrentPdo($db)->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_EXCEPTION);
    });
});

describe('reset', function (): void {
    it('does nothing without a connection', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);

        $db->reset();

        expect($db->isConnected)->toBeFalse()
            ->and($driver->connects)->toBe(0)
            ->and($driver->resets)->toBe([]);
    });

    it('rolls back a transaction the app began itself, and keeps the connection and its statements', function (): void {
        $db = databaseMemoryDb();
        $sql = 'SELECT COUNT(*) AS n FROM users';
        expect($db->fetchOne($sql)->unwrap()->int('n'))->toBe(0); // the statement is kept now
        $pdo = databaseCurrentPdo($db);
        (void) $db->execute('BEGIN');
        (void) $db->execute('INSERT INTO users (email) VALUES (?)', ['a@b.c']);

        $db->reset();

        expect($pdo->inTransaction())->toBeFalse()
            ->and(databaseCurrentPdo($db))->toBe($pdo)
            ->and($db->fetchOne($sql)->unwrap()->int('n'))->toBe(0);
    });

    it('lets a driver without a reset of its own be: only the rollback applies', function (): void {
        $db = databaseMemoryDb();
        $db->reset();

        expect($db->isConnected)->toBeTrue();
    });

    it('asks a resettable driver to reset the connection it has, once', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);
        $db->connect();
        $pdo = databaseCurrentPdo($db);

        $db->reset();

        expect($driver->resets)->toBe([$pdo])
            ->and(databaseCurrentPdo($db))->toBe($pdo)
            ->and($driver->connects)->toBe(1);
    });

    it('drops the connection instead of throwing when the reset fails', function (PDOException $failure): void {
        $driver = new ScriptedDriver();
        $driver->resetFailure = $failure;
        $db = new Database($driver);
        $db->connect();

        $db->reset();

        expect($db->isConnected)->toBeFalse();
        $driver->resetFailure = null;
        expect($db->fetchAll('SELECT 1 AS one'))->toHaveCount(1)
            ->and($driver->connects)->toBe(2);
    })->with([
        'connection lost' => [ScriptedPdo::lost()],
        'other failure' => [new PDOException('the reset failed')],
    ]);

    it('drops the connection when the rollback of a stray transaction fails', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);
        $pdo->beginTransaction();
        $pdo->rollBackFailure = ScriptedPdo::lost();

        $db->reset();

        expect($db->isConnected)->toBeFalse()
            ->and($driver->resets)->toBe([]); // the session is gone with the connection: nothing to reset
    });

    it('lets a defect propagate, and keeps the connection', function (): void {
        $driver = new ScriptedDriver();
        $driver->resetFailure = new RuntimeException('a bug');
        $db = new Database($driver);
        $db->connect();

        expect(fn() => $db->reset())->toThrow(RuntimeException::class, 'a bug')
            ->and($db->isConnected)->toBeTrue();
    });

    it('refuses inside transaction() and lock(): it would end the work', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);

        expect(fn() => $db->transaction(function (Database $db): Result {
            $db->reset();

            return ok(1);
        }))->toThrow(LogicException::class, "Can't reset inside a transaction or a lock")
            ->and(fn() => $db->lock('job', function (Database $db): Result {
                $db->reset();

                return ok(1);
            }))->toThrow(LogicException::class, "Can't reset inside a transaction or a lock")
            ->and($driver->resets)->toBe([]);
    });
});

describe('queries', function (): void {
    it('executes statements and reports the affected rows', function (): void {
        $db = databaseMemoryDb();

        $result = $db->execute('INSERT INTO users (email, age) VALUES (?, ?), (?, ?)', ['a@x.io', 30, 'b@x.io', 40]);
        expect($result->isOk())->toBeTrue()
            ->and($result->unwrap())->toBe(2);

        expect($db->execute('UPDATE users SET age = :age WHERE age > 35', ['age' => 50])->unwrap())->toBe(1)
            ->and($db->execute('DELETE FROM users WHERE id = 99')->unwrap())->toBe(0);
    });

    it('fetches all rows as Row objects', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email, age) VALUES (?, ?), (?, ?)', ['a@x.io', 30, 'b@x.io', null])->unwrap();

        $rows = $db->fetchAll('SELECT id, email, age FROM users ORDER BY id');

        expect($rows)->toHaveCount(2)
            ->and($rows[0])->toBeInstanceOf(Row::class)
            ->and($rows[0]->int('id'))->toBe(1)
            ->and($rows[0]->string('email'))->toBe('a@x.io')
            ->and($rows[0]->int('age'))->toBe(30)
            ->and($rows[1]->columns['age'])->toBeNull();
        expect($db->fetchAll('SELECT * FROM users WHERE id = 99'))->toBe([]);
    });

    it('fetches one row or Err(RowNotFound)', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['a@x.io'])->unwrap();

        $found = $db->fetchOne('SELECT email FROM users WHERE email = ?', ['a@x.io']);
        expect($found->isOk())->toBeTrue()
            ->and($found->unwrap()->string('email'))->toBe('a@x.io');

        $missing = $db->fetchOne('SELECT email FROM users WHERE email = ?', ['nobody@x.io']);
        expect($missing->isErr())->toBeTrue()
            ->and($missing->unwrapErr())->toBeInstanceOf(RowNotFound::class)
            ->and($missing->unwrapErr()->sql)->toBe('SELECT email FROM users WHERE email = ?')
            ->and($missing->unwrapErr()->params)->toBe(['nobody@x.io']);
    });

    it('streams rows lazily through Rows', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?), (?), (?)', ['a', 'b', 'c'])->unwrap();

        $rows = $db->query('SELECT email FROM users ORDER BY id');
        expect($rows)->toBeInstanceOf(RowsInterface::class);

        $emails = [];
        foreach ($rows as $row) {
            $emails[] = $row->string('email');
        }

        expect($emails)->toBe(['a', 'b', 'c']);
        // the iterator closed the cursor
        expect(fn() => $rows->next())->toThrow(LogicException::class, 'The result set is closed.');
    });

    it('steps through rows with next() and close()', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?), (?)', ['a', 'b'])->unwrap();

        $rows = $db->query('SELECT email FROM users ORDER BY id');
        expect($rows->next()?->string('email'))->toBe('a')
            ->and($rows->next()?->string('email'))->toBe('b')
            ->and($rows->next())->toBeNull();

        $rows->close();
        $rows->close(); // idempotent
        expect(fn() => $rows->all())->toThrow(LogicException::class);
    });

    it('closes the cursor when the iteration is abandoned, while the Rows is still alive', function (): void {
        $pdo = new ScriptedPdo();
        $rows = new Rows($pdo->query('SELECT 1 AS n UNION SELECT 2'));

        foreach ($rows as $row) {
            break;
        }
        unset($row);

        // before $rows is closed or destroyed: only the generator's finally can have done it
        expect($pdo->closes)->toBe(1);
    });

    it('closes the cursor when the loop body throws, while the Rows is still alive', function (): void {
        $pdo = new ScriptedPdo();
        $rows = new Rows($pdo->query('SELECT 1 AS n UNION SELECT 2'));

        expect(function () use ($rows): void {
            foreach ($rows as $row) {
                throw new DomainException('boom');
            }
        })->toThrow(DomainException::class, 'boom');

        expect($pdo->closes)->toBe(1);
    });

    it('ends the iteration with the closed error when the loop body closes the Rows', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?), (?), (?)', ['a', 'b', 'c'])->unwrap();
        $rows = $db->query('SELECT email FROM users ORDER BY id');
        $seen = 0;

        expect(function () use ($rows, &$seen): void {
            foreach ($rows as $row) {
                ++$seen;
                $rows->close();
            }
        })->toThrow(LogicException::class, 'The result set is closed.');
        expect($seen)->toBe(1);
    });

    it('refuses to iterate a closed Rows', function (): void {
        $rows = databaseMemoryDb()->query('SELECT 1 AS one');
        $rows->close();

        expect(function () use ($rows): void {
            foreach ($rows as $row) {
            }
        })->toThrow(LogicException::class, 'The result set is closed.');
    });

    it('all() closes the result set', function (): void {
        $db = databaseMemoryDb();
        $rows = $db->query('SELECT 1 AS one');

        expect($rows->all())->toHaveCount(1)
            ->and(fn() => $rows->next())->toThrow(LogicException::class);
    });

    it('reports a failed close of the cursor once, and does not throw it again from the destructor', function (): void {
        $pdo = new ScriptedPdo();
        $failures = 0;
        $rows = new Rows($pdo->query('SELECT 1'), onFailure: function () use (&$failures): void {
            ++$failures;
        });
        $pdo->closeFailure = new PDOException('the cursor could not be closed');

        expect(fn() => $rows->close())->toThrow(PDOException::class, 'could not be closed');
        $rows->close();
        unset($rows); // the destructor

        expect($failures)->toBe(1);
    });

    it('Rows closes the cursor when it is destroyed, once', function (): void {
        $pdo = new ScriptedPdo();
        $rows = new Rows($pdo->query('SELECT 1'));

        expect($pdo->closes)->toBe(0);

        unset($rows);

        expect($pdo->closes)->toBe(1);
    });

    it('Rows does not close the cursor again when it was closed', function (): void {
        $pdo = new ScriptedPdo();
        $rows = new Rows($pdo->query('SELECT 1'));

        $rows->close();
        $rows->close();
        unset($rows);

        expect($pdo->closes)->toBe(1);
    });

    it('fetchOne() leaves the cursor closed', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);

        expect($db->fetchOne('SELECT 1 AS one')->unwrap()->int('one'))->toBe(1)
            ->and($pdo->closes)->toBe(1)
            ->and($db->fetchOne('SELECT 1 AS one WHERE 0')->isErr())->toBeTrue()
            ->and($pdo->closes)->toBe(2);
    });

    it('reports the last insert id', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['b'])->unwrap();

        expect($db->lastInsertId())->toBe(2);
    });

    it('asks the driver for the sequence it was given', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY); INSERT INTO users DEFAULT VALUES');

        expect($db->lastInsertId('users_id_seq'))->toBe(1)
            ->and($pdo->lastInsertIdName)->toBe('users_id_seq')
            ->and($db->lastInsertId())->toBe(1)
            ->and($pdo->lastInsertIdName)->toBeNull();
    });

    it('throws when there is no generated id to read', function (bool $returnsFalse, string $reported): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo(); // nothing inserted: SQLite reports "0", as MySQL does
        $pdo->lastInsertIdReturnsFalse = $returnsFalse;
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->lastInsertId())->toThrow(
            LogicException::class,
            "No generated id to read (the driver reported {$reported}): read it right after an INSERT that affected a"
            . ' row, or use INSERT ... RETURNING.',
        );
    })->with(['no id' => [true, 'none'], '"0"' => [false, '"0"']]);

    it('runs a script of several statements on the managed connection, :memory: too', function (): void {
        $db = new Database(new Sqlite());
        $db->script(<<<'SQL'
            CREATE TABLE a (id INTEGER PRIMARY KEY);
            CREATE TABLE b (a_id INTEGER REFERENCES a (id));
            INSERT INTO a DEFAULT VALUES;
            SQL);

        expect($db->execute('INSERT INTO b (a_id) VALUES (1)')->unwrap())->toBe(1)
            ->and($db->fetchOne('SELECT count(*) AS n FROM a')->unwrap()->int('n'))->toBe(1);
    });

    it('stops a script at the failing statement and throws it, keeping what ran before (SQLite)', function (): void {
        $db = new Database(new Sqlite());

        expect(fn() => $db->script('CREATE TABLE a (id INTEGER); INSERT INTO missing DEFAULT VALUES; CREATE TABLE b (id INTEGER)'))
            ->toThrow(PDOException::class, 'no such table: missing');
        expect(array_map(
            static fn(Row $row): string => $row->string('name'),
            $db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"),
        ))->toBe(['a']);
    });

    it('drops a connection lost under a script, and does not run it again', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);
        $pdo = new ScriptedPdo();
        $pdo->execFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->script('CREATE TABLE t (id INTEGER)'))->toThrow(PDOException::class)
            ->and($pdo->execs)->toBe(1)
            ->and($driver->connects)->toBe(0)
            ->and($db->isConnected)->toBeFalse();

        $db->script('CREATE TABLE t (id INTEGER)');

        expect($driver->connects)->toBe(1);
    });

    it('throws when prepare() returns false', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->prepareReturnsFalse = true;
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT 1'))->toThrow(LogicException::class, "Can't prepare: SELECT 1");
    });
});

describe('constraint violations', function (): void {
    it('turns a UNIQUE violation into Err(ConstraintViolation) with SQLSTATE 23', function (): void {
        $db = databaseMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['dup@x.io'])->unwrap();

        $result = $db->execute('INSERT INTO users (email) VALUES (?)', ['dup@x.io']);

        expect($result->isErr())->toBeTrue();
        $violation = $result->unwrapErr();
        expect($violation)->toBeInstanceOf(ConstraintViolation::class)
            ->and($violation->sqlState)->toStartWith('23')
            ->and($violation->message)->toContain('UNIQUE');
    });

    it('also covers NOT NULL', function (): void {
        $db = databaseMemoryDb();

        expect($db->execute('INSERT INTO users (email) VALUES (NULL)')->unwrapErr())->toBeInstanceOf(ConstraintViolation::class);
    });

    // As documented: only execute() returns a violation. A statement that returns rows (INSERT ... RETURNING, SQLite
    // 3.35+, PostgreSQL, MariaDB) goes through fetchOne() or query(), where a violation throws.
    it('throws, not Err, for a violation of a statement that returns rows', function (): void {
        $db = databaseMemoryDb();
        $sql = 'INSERT INTO users (email) VALUES (?) RETURNING id';

        expect($db->fetchOne($sql, ['dup@x.io'])->unwrap()->int('id'))->toBe(1);

        expect(fn() => $db->fetchOne($sql, ['dup@x.io']))->toThrow(PDOException::class, 'UNIQUE');
        expect(fn() => $db->query($sql, ['dup@x.io']))->toThrow(PDOException::class, 'UNIQUE');
    });

    it('rethrows other database errors from execute()', function (): void {
        $db = databaseMemoryDb();

        expect(fn() => $db->execute('INSERT INTO nope (x) VALUES (1)'))->toThrow(PDOException::class);
    });

    it('ConstraintViolation::from ignores other exceptions', function (): void {
        expect(ConstraintViolation::from(new PDOException('x')))->toBeNull();
    });
});

describe('transactions', function (): void {
    it('commits when the work returns Ok', function (): void {
        $db = databaseMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            return ok('done');
        });

        expect($result->unwrap())->toBe('done')
            ->and($db->fetchAll('SELECT * FROM users'))->toHaveCount(1);
    });

    it('rolls back when the work returns Err', function (): void {
        $db = databaseMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            return err('nope');
        });

        expect($result->unwrapErr())->toBe('nope')
            ->and($db->fetchAll('SELECT * FROM users'))->toBe([]);
    });

    it('rolls back and rethrows when the work throws', function (): void {
        $db = databaseMemoryDb();

        expect(fn() => $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            throw new DomainException('boom');
        }))->toThrow(DomainException::class, 'boom');

        expect($db->fetchAll('SELECT * FROM users'))->toBe([])
            ->and(databaseCurrentPdo($db)->inTransaction())->toBeFalse();
    });

    it('throws instead of returning an Ok that stored nothing when a recovered failure aborted the transaction', function (): void {
        // PostgreSQL turns the COMMIT of an aborted transaction into a ROLLBACK, without an error
        [$db, $pdo] = databaseUsersDb(abortsTransaction: true);

        expect(fn() => $db->transaction(fn(Database $db): Result => databaseRecoverFromDuplicate($db)))
            ->toThrow(PDOException::class, 'current transaction is aborted');

        expect($pdo->inTransaction())->toBeFalse()
            ->and(databaseEmails($db))->toBe(['dup'])
            ->and($db->transaction(fn(): Result => ok('next'))->unwrap())->toBe('next')
            ->and($pdo->queries)->toBe(1); // the failure of the first transaction is not held against the next
    });

    it('throws instead of an Ok that stored nothing when a recovered fetch aborted the transaction', function (Closure $fail): void {
        [$db, $pdo] = databaseUsersDb(abortsTransaction: true);
        $pdo->nextFetchFailure = new PDOException('the fetch failed');

        $result = fn() => $db->transaction(function (Database $db) use ($fail): Result {
            try {
                $fail($db);
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // recovered from: the work still returns an Ok
            }

            return ok('recovered');
        });

        expect($result)->toThrow(PDOException::class, 'current transaction is aborted')
            ->and($pdo->inTransaction())->toBeFalse();
    })->with([
        'fetchOne()' => [fn(Database $db) => $db->fetchOne('SELECT email FROM users')],
        'fetchAll()' => [fn(Database $db) => $db->fetchAll('SELECT email FROM users')],
        'Rows::all()' => [fn(Database $db) => $db->query('SELECT email FROM users')->all()],
        'Rows::next()' => [fn(Database $db) => $db->query('SELECT email FROM users')->next()],
        'iterating Rows' => [static function (Database $db): void {
            foreach ($db->query('SELECT email FROM users') as $_) {
                // the first fetch fails
            }
        }],
    ]);

    it('throws instead of an Ok when a failure while iterating Rows aborted the transaction', function (): void {
        // SQLite steps to the next row on fetch: abs() of the smallest integer overflows on the second row
        [$db, $pdo] = databaseUsersDb(abortsTransaction: true);
        $db->execute('CREATE TABLE numbers (n INTEGER)')->unwrap();
        $db->execute('INSERT INTO numbers (n) VALUES (1), (?)', [PHP_INT_MIN])->unwrap();

        $seen = new ArrayObject();
        $result = fn() => $db->transaction(function (Database $db) use ($seen): Result {
            try {
                foreach ($db->query('SELECT abs(n) AS n FROM numbers') as $_) {
                    $seen[] = $_;
                }
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // recovered from
            }

            return ok('recovered');
        });

        expect($result)->toThrow(PDOException::class, 'current transaction is aborted')
            ->and($seen)->toHaveCount(1)
            ->and($pdo->inTransaction())->toBeFalse();
    });

    it('throws instead of an Ok when a recovered lastInsertId() aborted the transaction', function (): void {
        [$db, $pdo] = databaseUsersDb(abortsTransaction: true);
        $pdo->lastInsertIdFailure = new PDOException('currval of sequence is not yet defined in this session');

        $result = fn() => $db->transaction(function (Database $db): Result {
            try {
                (void) $db->lastInsertId('users_id_seq');
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // recovered from
            }

            return ok('recovered');
        });

        expect($result)->toThrow(PDOException::class, 'current transaction is aborted');
    });

    it('throws instead of an Ok when a recovered lock() or unlock failure aborted the transaction', function (bool $inUnlock): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);
        $pdo = new ScriptedPdo();
        $pdo->abortsTransactionOnFailure = true;
        databaseInjectPdo($db, $pdo);
        if ($inUnlock) {
            $driver->unlockFailures = ['job' => new PDOException('the unlock failed')];
        } else {
            $driver->answers = [new PDOException('the lock query failed')];
        }

        $result = fn() => $db->transaction(function (Database $db): Result {
            try {
                (void) $db->lock('job', fn(): Result => ok(1));
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // recovered from
            }

            return ok('recovered');
        });

        // a failed unlock is swallowed by lock(), so the work never sees it: only the commit does
        expect($result)->toThrow(PDOException::class, 'current transaction is aborted');
    })->with([
        'tryLock' => false,
        'unlock' => true,
    ]);

    it('commits a recovered failure where the server only undoes the failed statement (MySQL, SQLite)', function (): void {
        [$db, $pdo] = databaseUsersDb(abortsTransaction: false);

        $result = $db->transaction(fn(Database $db): Result => databaseRecoverFromDuplicate($db));

        expect($result->unwrap())->toBe(0)
            ->and(databaseEmails($db))->toBe(['dup', 'first'])
            ->and($pdo->queries)->toBe(1); // the one probe, sent because a statement failed
    });

    it('sends no extra statement unless one failed inside the transaction', function (): void {
        [$db, $pdo] = databaseUsersDb(abortsTransaction: true);

        // a violation outside a transaction aborts nothing
        expect($db->execute('INSERT INTO users (email) VALUES (?)', ['dup'])->isErr())->toBeTrue();
        $result = $db->transaction(fn(Database $db): Result => $db->execute('INSERT INTO users (email) VALUES (?)', ['a']));

        expect($result->isOk())->toBeTrue()
            ->and(databaseEmails($db))->toBe(['a', 'dup'])
            ->and($pdo->queries)->toBe(0);
    });

    it('refuses nested transactions', function (): void {
        $db = databaseMemoryDb();

        $result = fn() => $db->transaction(fn(Database $db) => $db->transaction(fn() => ok(1)));

        expect($result)->toThrow(LogicException::class, 'Transactions cannot be nested.');
        // the outer one was rolled back, and the next one starts
        expect(databaseCurrentPdo($db)->inTransaction())->toBeFalse()
            ->and($db->transaction(fn() => ok('next'))->unwrap())->toBe('next');
    });

    it('refuses to disconnect inside the work: the rest of it would run outside the transaction', function (): void {
        $db = databaseMemoryDb();
        $pdo = databaseCurrentPdo($db);

        $result = fn() => $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();
            $db->disconnect();

            return ok('unreachable');
        });

        expect($result)->toThrow(LogicException::class, "Can't disconnect inside a transaction or a lock");
        // the work was rolled back on its own connection, which is still the one in use
        expect(databaseCurrentPdo($db))->toBe($pdo)
            ->and($pdo->inTransaction())->toBeFalse()
            ->and($db->fetchAll('SELECT * FROM users'))->toBe([]);
    });

    it('says it wants a Result when the work returns something else, and rolls back', function (mixed $returned): void {
        $db = databaseMemoryDb();
        $pdo = databaseCurrentPdo($db);

        // e.g. a block closure that forgets its `return`
        expect(fn() => $db->transaction(function (Database $db) use ($returned): mixed {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            return $returned;
        }))->toThrow(TypeError::class, Result::class);

        expect($pdo->inTransaction())->toBeFalse()
            ->and($db->fetchAll('SELECT * FROM users'))->toBe([])
            ->and($db->transaction(fn() => ok('next'))->unwrap())->toBe('next');
    })->with([
        'null' => [null],
        'an int' => [1],
    ]);

    it('tolerates work that ended the transaction itself', function (): void {
        $db = databaseMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();
            $db->execute('COMMIT')->unwrap();

            return err('already committed');
        });

        expect($result->isErr())->toBeTrue()
            ->and($db->fetchAll('SELECT * FROM users'))->toHaveCount(1);
    });

    it('throws a failure at COMMIT, never returns it as Err, and leaves a clean connection', function (): void {
        $db = new Database(new Sqlite());
        foreach ([
            'PRAGMA foreign_keys = ON',
            'CREATE TABLE parents (id INTEGER PRIMARY KEY)',
            'CREATE TABLE children (parent_id INTEGER REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)',
        ] as $sql) {
            $db->execute($sql)->unwrap();
        }

        // the INSERT passes: the deferred constraint is only checked at COMMIT
        expect(fn() => $db->transaction(fn(Database $db) => $db->execute('INSERT INTO children VALUES (1)')))
            ->toThrow(PDOException::class, 'FOREIGN KEY constraint failed');

        // SQLite keeps the transaction open after a failed COMMIT: the rollback closed it
        expect($db->isConnected)->toBeTrue()
            ->and(databaseCurrentPdo($db)->inTransaction())->toBeFalse()
            ->and($db->fetchAll('SELECT * FROM children'))->toBe([])
            ->and($db->transaction(fn() => ok('next'))->unwrap())->toBe('next');
    });

    it('drops the connection when COMMIT and the rollback after it both fail, the COMMIT failure propagating', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->commitFailure = ScriptedPdo::lost();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->transaction(fn() => ok(1)))->toThrow(PDOException::class, 'MySQL server has gone away');
        expect($db->isConnected)->toBeFalse();
    });

    it('drops the connection when the rollback itself fails, keeping the work\'s own exception', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->transaction(fn() => throw new DomainException('work failed')))
            ->toThrow(DomainException::class, 'work failed');
        expect($db->isConnected)->toBeFalse();
    });

    it('drops the connection when the rollback of an Err fails', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);

        $result = $db->transaction(fn() => err('x'));

        expect($result->isErr())->toBeTrue()
            ->and($db->isConnected)->toBeFalse();
    });
});

describe('lost connection', function (): void {
    dataset('lost connections', [
        'MySQL gone away (2006)' => [ScriptedPdo::lost(2_006)],
        'MySQL lost during query (2013)' => [ScriptedPdo::lost(2_013)],
        'MariaDB idle disconnect (4031)' => [ScriptedPdo::lost(4_031)],
        'SQLSTATE class 08' => [ScriptedPdo::lost(7, '08006')],
    ]);

    dataset('other failures', [
        'syntax error' => [(function (): PDOException {
            $e = new PDOException('syntax');
            $e->errorInfo = ['42000', 1_064, 'syntax'];

            return $e;
        })()],
        'no errorInfo' => [new PDOException('plain')],
    ]);

    it('drops the connection and retries only the prepare once', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->prepareFailures = [$failure];
        databaseInjectPdo($db, $stale);

        $rows = $db->fetchAll('SELECT 1 AS one');

        expect($rows[0]->int('one'))->toBe(1)
            ->and($stale->prepares)->toBe(1)
            ->and(databaseCurrentPdo($db))->not->toBe($stale)
            ->and($db->isConnected)->toBeTrue();
    })->with('lost connections');

    it('gives up when the retried prepare fails too', function (): void {
        // a second failure can't happen on a real fresh connection, so make the retry fail with a bad statement
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->prepareFailures = [ScriptedPdo::lost()];
        databaseInjectPdo($db, $stale);

        // the message is the fresh connection's: the stale one only says "gone away"
        expect(fn() => $db->fetchAll('SELECT * FROM missing_table'))->toThrow(PDOException::class, 'no such table');

        expect($stale->prepares)->toBe(1)
            ->and(databaseCurrentPdo($db))->not->toBe($stale)
            ->and($db->isConnected)->toBeTrue()
            ->and($db->fetchAll('SELECT 3 AS three')[0]->int('three'))->toBe(3);
    });

    it('rethrows a failed execute, never re-sends it, and drops the connection', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->executeFailure = $failure;
        databaseInjectPdo($db, $stale);

        expect(fn() => $db->execute('SELECT 1'))->toThrow(PDOException::class, 'MySQL server has gone away');

        expect($stale->prepares)->toBe(1)
            ->and($stale->executes)->toBe(1)
            ->and($db->isConnected)->toBeFalse();

        // next query reconnects
        expect($db->fetchAll('SELECT 2 AS two')[0]->int('two'))->toBe(2);
    })->with('lost connections');

    it('keeps the connection on failures that are not a lost connection', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->prepareFailures = [$failure];
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT 1'))->toThrow(PDOException::class);

        expect($pdo->prepares)->toBe(1)
            ->and(databaseCurrentPdo($db))->toBe($pdo);
    })->with('other failures');

    it('keeps the connection when execute fails for another reason', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->executeFailure = $failure;
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->execute('SELECT 1'))->toThrow(PDOException::class);

        expect($db->isConnected)->toBeTrue();
    })->with('other failures');

    it('drops a lost connection that reports itself inside a transaction, as pdo_pgsql does', function (): void {
        // pdo_pgsql's inTransaction() is true on a dead connection: only transaction() or lock() may pin it
        $db = new Database(new SqliteLosingLike(new Postgres('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->reportsTransactionWhenDead = true;
        $stale->executeFailure = ScriptedPdo::lost(7);
        databaseInjectPdo($db, $stale);

        expect(fn() => $db->execute('SELECT 1'))->toThrow(PDOException::class);
        expect($db->isConnected)->toBeFalse()
            ->and($db->fetchAll('SELECT 2 AS two')[0]->int('two'))->toBe(2)
            ->and(databaseCurrentPdo($db))->not->toBe($stale);
    });

    it('starts a transaction on a new connection when the old one reports itself inside one', function (): void {
        $db = new Database(new SqliteLosingLike(new Postgres('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->reportsTransactionWhenDead = true;
        $stale->beginFailures = [ScriptedPdo::lost(7)];
        databaseInjectPdo($db, $stale);

        $result = $db->transaction(fn(Database $db) => ok($db->fetchAll('SELECT 1 AS one')[0]->int('one')));

        expect($result->unwrap())->toBe(1)
            ->and($stale->begins)->toBe(1)
            ->and(databaseCurrentPdo($db))->not->toBe($stale);
    });

    it('throws what connect() throws while the server is down, and connects again once it is back', function (): void {
        $driver = new ScriptedDriver();
        $driver->connectFailures = [new PDOException('Connection refused')];
        $db = new Database($driver);
        $stale = new ScriptedPdo();
        $stale->prepareFailures = [ScriptedPdo::lost()];
        databaseInjectPdo($db, $stale);

        expect(fn() => $db->fetchAll('SELECT 1 AS one'))->toThrow(PDOException::class, 'Connection refused');
        expect($db->isConnected)->toBeFalse()
            ->and($driver->connects)->toBe(1);

        expect($db->fetchAll('SELECT 2 AS two')[0]->int('two'))->toBe(2)
            ->and($driver->connects)->toBe(2)
            ->and($db->isConnected)->toBeTrue();
    });

    it('retries nothing inside a transaction, and drops the connection when it ends', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->rollBackFailure = ScriptedPdo::lost(); // as on the real dead connection
        databaseInjectPdo($db, $stale);

        expect(fn() => $db->transaction(function (Database $db) use ($stale) {
            $stale->prepareFailures = [ScriptedPdo::lost()];

            return ok($db->fetchAll('SELECT 1'));
        }))->toThrow(PDOException::class, 'MySQL server has gone away');

        expect($stale->prepares)->toBe(1)
            ->and($db->isConnected)->toBeFalse();
    });

    it('never runs the rest of a transaction on a new connection, outside the transaction', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $stale);

        expect(fn() => $db->transaction(function (Database $db) use ($stale) {
            $stale->executeFailure = ScriptedPdo::lost();
            try {
                $db->execute('SELECT 1')->unwrap();
            } catch (PDOException) {
                // swallowed: a write after it would autocommit on a new connection
            }

            expect(databaseCurrentPdo($db))->toBe($stale);

            return $db->execute('CREATE TABLE autocommitted (id INTEGER)');
        }))->toThrow(PDOException::class, 'MySQL server has gone away');

        expect($stale->executes)->toBe(2)
            ->and($db->isConnected)->toBeFalse()
            ->and($db->fetchAll('SELECT 2 AS two')[0]->int('two'))->toBe(2);
    });

    it('retries the BEGIN of a transaction on a fresh connection', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->beginFailures = [ScriptedPdo::lost()];
        databaseInjectPdo($db, $stale);

        $result = $db->transaction(fn(Database $db) => ok($db->fetchAll('SELECT 1 AS one')[0]->int('one')));

        expect($result->unwrap())->toBe(1)
            ->and($stale->begins)->toBe(1)
            ->and(databaseCurrentPdo($db))->not->toBe($stale);
    });

    it('does not retry a BEGIN that failed for another reason', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->beginFailures = [new PDOException('nope')];
        databaseInjectPdo($db, $pdo);

        expect(fn() => $db->transaction(fn() => ok(1)))->toThrow(PDOException::class, 'nope');
        expect($pdo->begins)->toBe(1);
    });
});

describe('locks', function (): void {
    it('runs the work holding the lock, then releases it', function (): void {
        $name = uniqid('job-', true);
        $db = new Database(new Sqlite());
        $other = new Database(new Sqlite());

        $result = $db->lock($name, function () use ($other, $name): mixed {
            expect($other->lock($name, fn(): mixed => ok(null))->isErr())->toBeTrue();

            return ok('done');
        });

        expect($result->unwrap())->toBe('done')
            ->and($other->lock($name, fn(): mixed => ok('next'))->unwrap())->toBe('next');
    });

    it('passes an Err of the work through and releases the lock', function (): void {
        $name = uniqid('job-', true);
        $db = new Database(new Sqlite());

        expect($db->lock($name, fn(): mixed => err('failed'))->unwrapErr())->toBe('failed')
            ->and($db->lock($name, fn(): mixed => ok(true))->isOk())->toBeTrue();
    });

    it('returns Err(LockNotAcquired) after the timeout, never running the work', function (): void {
        $name = uniqid('job-', true);
        $holder = new Database(new Sqlite());
        $ran = false;
        $started = hrtime(true);

        $error = $holder->lock($name, fn(): mixed => ok(
            new Database(new Sqlite())->lock($name, function () use (&$ran): mixed {
                $ran = true;

                return ok(null);
            }, timeout: 1)->unwrapErr(),
        ))->unwrap();

        expect($error)->toBeInstanceOf(LockNotAcquired::class)
            ->and($error->name)->toBe($name)
            ->and($error->timeout)->toBe(1)
            ->and(hrtime(true) - $started)->toBeGreaterThanOrEqual(1_000_000_000)
            ->and(hrtime(true) - $started)->toBeLessThan(5_000_000_000)
            ->and($ran)->toBeFalse();
    });

    it('waits for a lock that is busy for a while, polling', function (): void {
        $driver = new ScriptedDriver();
        $driver->answers = [false, false];
        $db = new Database($driver);
        $started = hrtime(true);

        $result = $db->lock('job', fn(): mixed => ok('done'), timeout: 1);
        $waited = hrtime(true) - $started;

        // two misses, each followed by a pause of 50 ms
        expect($result->unwrap())->toBe('done')
            ->and($driver->tryLocks)->toBe(3)
            ->and($waited)->toBeGreaterThanOrEqual(90_000_000)
            ->and($waited)->toBeLessThan(900_000_000)
            ->and($driver->unlocked)->toHaveCount(1);
    });

    it('tries once, without waiting, when the timeout is 0', function (): void {
        $driver = new ScriptedDriver();
        $driver->answers = [false]; // a second try would be granted
        $db = new Database($driver);
        $ran = false;

        $error = $db->lock('job', function () use (&$ran): mixed {
            $ran = true;

            return ok(null);
        })->unwrapErr();

        expect($error)->toBeInstanceOf(LockNotAcquired::class)
            ->and($driver->tryLocks)->toBe(1)
            ->and($ran)->toBeFalse()
            ->and($driver->unlocked)->toBe([]);
    });

    it('reconnects when the connection is lost as the lock is taken', function (): void {
        $driver = new ScriptedDriver();
        $driver->answers = [ScriptedPdo::lost()];
        $db = new Database($driver);
        $ran = false;

        $result = $db->lock('job', function () use (&$ran): mixed {
            $ran = true;

            return ok('done');
        });

        expect($result->unwrap())->toBe('done')
            ->and($ran)->toBeTrue()
            ->and($driver->connects)->toBe(2)
            ->and($driver->tryLocks)->toBe(2)
            ->and($driver->unlocked)->toBe([databaseCurrentPdo($db)]);
    });

    it('refuses to disconnect while holding a lock, which would release it', function (): void {
        $driver = new ScriptedDriver();
        $db = new Database($driver);

        expect(fn(): mixed => $db->lock('job', function (DatabaseInterface $db): never {
            $db->disconnect();
        }))->toThrow(LogicException::class, "Can't disconnect inside a transaction or a lock");

        expect($driver->connects)->toBe(1)
            ->and($driver->unlocked)->toHaveCount(1)
            ->and($db->isConnected)->toBeTrue();
    });

    it('releases the lock when the work throws', function (): void {
        $name = uniqid('job-', true);
        $db = new Database(new Sqlite());

        expect(fn(): mixed => $db->lock($name, fn(): never => throw new RuntimeException('boom')))
            ->toThrow(RuntimeException::class, 'boom');
        expect(new Database(new Sqlite())->lock($name, fn(): mixed => ok(true))->isOk())->toBeTrue();
    });

    it('refuses to take a lock it already holds', function (): void {
        $db = new Database(new Sqlite());

        expect(fn(): mixed => $db->lock('job', fn(DatabaseInterface $db): mixed => $db->lock('job', fn(): mixed => ok(null))))
            ->toThrow(LogicException::class, 'The lock job is already held.');
    });

    it('refuses a negative timeout', function (): void {
        expect(fn(): mixed => new Database(new Sqlite())->lock('job', fn(): mixed => ok(null), timeout: -1))
            ->toThrow(InvalidArgumentException::class);
    });

    it('never replaces a lost connection while holding a lock', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);

        expect(fn(): mixed => $db->lock(uniqid('job-', true), function (DatabaseInterface $db) use ($pdo): mixed {
            $pdo->prepareFailures = [ScriptedPdo::lost()];

            return ok($db->fetchAll('SELECT 1'));
        }))->toThrow(PDOException::class);

        expect($pdo->prepares)->toBe(1)
            ->and(databaseCurrentPdo($db))->toBe($pdo);
    });

    it('keeps a lock held while another lock of a different name ends', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);

        expect(fn(): mixed => $db->lock(uniqid('outer-', true), function (DatabaseInterface $db) use ($pdo): mixed {
            $db->lock(uniqid('inner-', true), fn(): mixed => ok(null))->unwrap();
            $pdo->prepareFailures = [ScriptedPdo::lost()];

            return ok($db->fetchAll('SELECT 1'));
        }))->toThrow(PDOException::class);

        expect($pdo->prepares)->toBe(1)
            ->and(databaseCurrentPdo($db))->toBe($pdo);
    });

    it('keeps failing on the lost connection for the rest of the work holding a lock', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        databaseInjectPdo($db, $pdo);

        expect(fn(): mixed => $db->lock(uniqid('job-', true), function (DatabaseInterface $db) use ($pdo): mixed {
            $pdo->executeFailure = ScriptedPdo::lost();
            try {
                $db->execute('SELECT 1')->unwrap();
            } catch (PDOException) {
                // swallowed: the work must still not go on without the lock
            }

            return ok($db->fetchAll('SELECT 2'));
        }))->toThrow(PDOException::class, 'MySQL server has gone away');

        expect($pdo->executes)->toBe(2);
    });

    it('keeps the dead connection when a rollback fails inside the lock, so the work never goes on without it', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        databaseInjectPdo($db, $pdo);
        $sameConnection = null;

        $db->lock(uniqid('job-', true), function (DatabaseInterface $db) use ($pdo, &$sameConnection): mixed {
            try {
                (void) $db->transaction(fn(): mixed => err('x'));
            } catch (PDOException) {
                // swallowed: the lock died with the connection, and the work must not go on without it
            }

            $sameConnection = databaseCurrentPdo($db) === $pdo;

            return ok(null);
        })->unwrap();

        expect($sameConnection)->toBeTrue();
    });

    it('keeps the transaction\'s connection when a lock inside it fails to release, then drops it', function (): void {
        $driver = new ScriptedDriver();
        $driver->unlockFailures = ['job' => new PDOException('current transaction is aborted')];
        $db = new Database($driver);
        (void) $db->execute('CREATE TABLE t (id INTEGER)');
        $pdo = databaseCurrentPdo($db);

        $result = $db->transaction(function (DatabaseInterface $db): mixed {
            (void) $db->lock('job', fn(): mixed => ok(null));
            (void) $db->execute('INSERT INTO t VALUES (1)'); // still inside the transaction

            return err('undo');
        });

        expect($result->unwrapErr())->toBe('undo')
            ->and($pdo->query('SELECT COUNT(*) FROM t')->fetchColumn())->toBe(0)
            ->and($driver->connects)->toBe(1)
            ->and($db->isConnected)->toBeFalse(); // dropping it releases the lock the unlock left held
    });

    it('keeps an outer lock\'s connection when an inner lock fails to release, then drops it', function (): void {
        $driver = new ScriptedDriver();
        $driver->unlockFailures = ['inner' => new PDOException('gone')];
        $db = new Database($driver);
        $sameConnection = null;

        $db->lock('outer', function (DatabaseInterface $db) use (&$sameConnection): mixed {
            $pdo = databaseCurrentPdo($db);
            (void) $db->lock('inner', fn(): mixed => ok(null));
            $sameConnection = databaseCurrentPdo($db) === $pdo;

            return ok(null);
        })->unwrap();

        expect($sameConnection)->toBeTrue()
            ->and($driver->unlocked)->toHaveCount(2)
            ->and($driver->unlocked[0])->toBe($driver->unlocked[1])
            ->and($db->isConnected)->toBeFalse();
    });

    it('drops the connection when the unlock fails, keeping the work\'s own exception', function (): void {
        $driver = new class implements DriverInterface {
            public function connect(): PDO
            {
                return new PDO('sqlite::memory:');
            }

            public function isConnectionLost(PDOException $e): bool
            {
                return false;
            }

            public function isParameterMismatch(PDOException $e): bool
            {
                return false;
            }

            public function tryLock(PDO $pdo, string $name): bool
            {
                return true;
            }

            public function unlock(PDO $pdo, string $name): void
            {
                throw new PDOException('gone');
            }
        };
        $db = new Database($driver);

        expect(fn(): mixed => $db->lock('job', fn(): never => throw new RuntimeException('boom')))
            ->toThrow(RuntimeException::class, 'boom');
        expect($db->isConnected)->toBeFalse();
    });
});
