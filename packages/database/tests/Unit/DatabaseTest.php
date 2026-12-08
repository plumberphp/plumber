<?php

declare(strict_types=1);

use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Database\Database;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Rows;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\ValueObject\Row;
use Plumber\Database\Tests\Support\ScriptedPdo;
use Plumber\Database\Tests\Support\SqliteLosingLike;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

function plumberMemoryDb(): Database
{
    $db = new Database(new Sqlite());
    $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, age INTEGER)')
        ->unwrap();

    return $db;
}

function plumberInjectPdo(Database $db, ?PDO $pdo): void
{
    new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);
}

function plumberCurrentPdo(Database $db): ?PDO
{
    return new ReflectionProperty(Database::class, 'pdo')->getValue($db);
}

describe('connection lifecycle', function (): void {
    it('connects lazily and reports the state', function (): void {
        $db = new Database(new Sqlite());

        expect($db->isConnected)->toBeFalse();

        $db->connect();
        expect($db->isConnected)->toBeTrue();

        $pdo = plumberCurrentPdo($db);
        $db->connect(); // idempotent
        expect(plumberCurrentPdo($db))->toBe($pdo);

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
        $db = plumberMemoryDb();
        $pdo = plumberCurrentPdo($db);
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
        plumberInjectPdo($db, $pdo);

        $db->disconnect();

        expect($db->isConnected)->toBeFalse();
    });

    it('lets driver options override the defaults, except exceptions', function (): void {
        $db = new Database(new Sqlite(options: [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
        ]));
        $db->connect();

        expect(plumberCurrentPdo($db)->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE))->toBe(PDO::FETCH_NUM)
            ->and(plumberCurrentPdo($db)->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_EXCEPTION);
    });
});

describe('queries', function (): void {
    it('executes statements and reports the affected rows', function (): void {
        $db = plumberMemoryDb();

        $result = $db->execute('INSERT INTO users (email, age) VALUES (?, ?), (?, ?)', ['a@x.io', 30, 'b@x.io', 40]);
        expect($result->isOk())->toBeTrue()
            ->and($result->unwrap())->toBe(2);

        expect($db->execute('UPDATE users SET age = :age WHERE age > 35', ['age' => 50])->unwrap())->toBe(1)
            ->and($db->execute('DELETE FROM users WHERE id = 99')->unwrap())->toBe(0);
    });

    it('fetches all rows as Row objects', function (): void {
        $db = plumberMemoryDb();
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
        $db = plumberMemoryDb();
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
        $db = plumberMemoryDb();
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
        $db = plumberMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?), (?)', ['a', 'b'])->unwrap();

        $rows = $db->query('SELECT email FROM users ORDER BY id');
        expect($rows->next()?->string('email'))->toBe('a')
            ->and($rows->next()?->string('email'))->toBe('b')
            ->and($rows->next())->toBeNull();

        $rows->close();
        $rows->close(); // idempotent
        expect(fn() => $rows->all())->toThrow(LogicException::class);
    });

    it('closes the cursor when iteration is abandoned', function (): void {
        $db = plumberMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?), (?)', ['a', 'b'])->unwrap();

        $rows = $db->query('SELECT email FROM users');
        foreach ($rows as $row) {
            break;
        }
        unset($row);
        // generator destroyed with the loop's temporary; closing again is harmless
        $rows->close();

        expect($db->fetchAll('SELECT email FROM users'))->toHaveCount(2);
    });

    it('all() closes the result set', function (): void {
        $db = plumberMemoryDb();
        $rows = $db->query('SELECT 1 AS one');

        expect($rows->all())->toHaveCount(1)
            ->and(fn() => $rows->next())->toThrow(LogicException::class);
    });

    it('Rows closes itself on destruct', function (): void {
        $statement = plumberStatement();
        $rows = new Rows($statement);
        unset($rows); // must not throw

        expect(true)->toBeTrue();
    });

    it('reports the last insert id', function (): void {
        $db = plumberMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['b'])->unwrap();

        expect($db->lastInsertId())->toBe('2');
    });

    it('throws when the driver reports no insert id', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->lastInsertIdReturnsFalse = true;
        plumberInjectPdo($db, $pdo);

        expect(fn() => $db->lastInsertId())->toThrow(LogicException::class, 'The driver reported no insert ID.');
    });

    it('throws when prepare() returns false', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->prepareReturnsFalse = true;
        plumberInjectPdo($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT 1'))->toThrow(LogicException::class, "Can't prepare: SELECT 1");
    });
});

function plumberStatement(): PDOStatement
{
    return new PDO('sqlite::memory:')->query('SELECT 1');
}

describe('constraint violations', function (): void {
    it('turns a UNIQUE violation into Err(ConstraintViolation) with SQLSTATE 23', function (): void {
        $db = plumberMemoryDb();
        $db->execute('INSERT INTO users (email) VALUES (?)', ['dup@x.io'])->unwrap();

        $result = $db->execute('INSERT INTO users (email) VALUES (?)', ['dup@x.io']);

        expect($result->isErr())->toBeTrue();
        $violation = $result->unwrapErr();
        expect($violation)->toBeInstanceOf(ConstraintViolation::class)
            ->and($violation->sqlState)->toStartWith('23')
            ->and($violation->message)->toContain('UNIQUE');
    });

    it('also covers NOT NULL', function (): void {
        $db = plumberMemoryDb();

        expect($db->execute('INSERT INTO users (email) VALUES (NULL)')->unwrapErr())->toBeInstanceOf(ConstraintViolation::class);
    });

    it('rethrows other database errors from execute()', function (): void {
        $db = plumberMemoryDb();

        expect(fn() => $db->execute('INSERT INTO nope (x) VALUES (1)'))->toThrow(PDOException::class);
    });

    it('ConstraintViolation::from ignores other exceptions', function (): void {
        expect(ConstraintViolation::from(new PDOException('x')))->toBeNull();
    });
});

describe('transactions', function (): void {
    it('commits when the work returns Ok', function (): void {
        $db = plumberMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            return ok('done');
        });

        expect($result->unwrap())->toBe('done')
            ->and($db->fetchAll('SELECT * FROM users'))->toHaveCount(1);
    });

    it('rolls back when the work returns Err', function (): void {
        $db = plumberMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            return err('nope');
        });

        expect($result->unwrapErr())->toBe('nope')
            ->and($db->fetchAll('SELECT * FROM users'))->toBe([]);
    });

    it('rolls back and rethrows when the work throws', function (): void {
        $db = plumberMemoryDb();

        expect(fn() => $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();

            throw new DomainException('boom');
        }))->toThrow(DomainException::class, 'boom');

        expect($db->fetchAll('SELECT * FROM users'))->toBe([])
            ->and(plumberCurrentPdo($db)->inTransaction())->toBeFalse();
    });

    it('refuses nested transactions', function (): void {
        $db = plumberMemoryDb();

        $result = fn() => $db->transaction(fn(Database $db) => $db->transaction(fn() => ok(1)));

        expect($result)->toThrow(LogicException::class, 'Transactions cannot be nested.');
        // the outer one was rolled back
        expect(plumberCurrentPdo($db)->inTransaction())->toBeFalse();
    });

    it('tolerates work that ended the transaction itself', function (): void {
        $db = plumberMemoryDb();

        $result = $db->transaction(function (Database $db) {
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a'])->unwrap();
            $db->execute('COMMIT')->unwrap();

            return err('already committed');
        });

        expect($result->isErr())->toBeTrue()
            ->and($db->fetchAll('SELECT * FROM users'))->toHaveCount(1);
    });

    it('drops the connection when the rollback itself fails, keeping the work\'s own exception', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        plumberInjectPdo($db, $pdo);

        expect(fn() => $db->transaction(fn() => throw new DomainException('work failed')))
            ->toThrow(DomainException::class, 'work failed');
        expect($db->isConnected)->toBeFalse();
    });

    it('drops the connection when the rollback of an Err fails', function (): void {
        $db = new Database(new Sqlite());
        $pdo = new ScriptedPdo();
        $pdo->rollBackFailure = ScriptedPdo::lost();
        plumberInjectPdo($db, $pdo);

        $result = $db->transaction(fn() => err('x'));

        expect($result->isErr())->toBeTrue()
            ->and($db->isConnected)->toBeFalse();
    });
});

describe('lost connection', function (): void {
    dataset('lost connections', [
        'MySQL gone away (2006)' => [ScriptedPdo::lost(2006)],
        'MySQL lost during query (2013)' => [ScriptedPdo::lost(2013)],
        'MariaDB idle disconnect (4031)' => [ScriptedPdo::lost(4031)],
        'SQLSTATE class 08' => [ScriptedPdo::lost(7, '08006')],
    ]);

    dataset('other failures', [
        'syntax error' => [(function (): PDOException {
            $e = new PDOException('syntax');
            $e->errorInfo = ['42000', 1064, 'syntax'];

            return $e;
        })()],
        'no errorInfo' => [new PDOException('plain')],
    ]);

    it('drops the connection and retries only the prepare once', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->prepareFailures = [$failure];
        plumberInjectPdo($db, $stale);

        $rows = $db->fetchAll('SELECT 1 AS one');

        expect($rows[0]->int('one'))->toBe(1)
            ->and($stale->prepares)->toBe(1)
            ->and(plumberCurrentPdo($db))->not->toBe($stale)
            ->and($db->isConnected)->toBeTrue();
    })->with('lost connections');

    it('gives up when the retried prepare fails too', function (): void {
        // a second failure can't happen on a real fresh connection, so make the retry fail with a bad statement
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->prepareFailures = [ScriptedPdo::lost()];
        plumberInjectPdo($db, $stale);

        expect(fn() => $db->fetchAll('SELECT * FROM missing_table'))->toThrow(PDOException::class);
    });

    it('rethrows a failed execute, never re-sends it, and drops the connection', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->executeFailure = $failure;
        plumberInjectPdo($db, $stale);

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
        plumberInjectPdo($db, $pdo);

        expect(fn() => $db->fetchAll('SELECT 1'))->toThrow(PDOException::class);

        expect($pdo->prepares)->toBe(1)
            ->and(plumberCurrentPdo($db))->toBe($pdo);
    })->with('other failures');

    it('keeps the connection when execute fails for another reason', function (PDOException $failure): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->executeFailure = $failure;
        plumberInjectPdo($db, $pdo);

        expect(fn() => $db->execute('SELECT 1'))->toThrow(PDOException::class);

        expect($db->isConnected)->toBeTrue();
    })->with('other failures');

    it('retries nothing inside a transaction, and drops the connection when it ends', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $stale = new ScriptedPdo();
        $stale->rollBackFailure = ScriptedPdo::lost(); // as on the real dead connection
        plumberInjectPdo($db, $stale);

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
        plumberInjectPdo($db, $stale);

        expect(fn() => $db->transaction(function (Database $db) use ($stale) {
            $stale->executeFailure = ScriptedPdo::lost();
            try {
                $db->execute('SELECT 1')->unwrap();
            } catch (PDOException) {
                // swallowed: a write after it would autocommit on a new connection
            }

            expect(plumberCurrentPdo($db))->toBe($stale);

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
        plumberInjectPdo($db, $stale);

        $result = $db->transaction(fn(Database $db) => ok($db->fetchAll('SELECT 1 AS one')[0]->int('one')));

        expect($result->unwrap())->toBe(1)
            ->and($stale->begins)->toBe(1)
            ->and(plumberCurrentPdo($db))->not->toBe($stale);
    });

    it('does not retry a BEGIN that failed for another reason', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        $pdo->beginFailures = [new PDOException('nope')];
        plumberInjectPdo($db, $pdo);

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
            ->and($ran)->toBeFalse();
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
        plumberInjectPdo($db, $pdo);

        expect(fn(): mixed => $db->lock(uniqid('job-', true), function (DatabaseInterface $db) use ($pdo): mixed {
            $pdo->prepareFailures = [ScriptedPdo::lost()];

            return ok($db->fetchAll('SELECT 1'));
        }))->toThrow(PDOException::class);

        expect($pdo->prepares)->toBe(1)
            ->and(plumberCurrentPdo($db))->toBe($pdo);
    });

    it('keeps failing on the lost connection for the rest of the work holding a lock', function (): void {
        $db = new Database(new SqliteLosingLike(new MySql('app', 'root', '')));
        $pdo = new ScriptedPdo();
        plumberInjectPdo($db, $pdo);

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
