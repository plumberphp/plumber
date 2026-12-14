<?php

declare(strict_types=1);

use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Internal\Prepared;
use Plumber\Database\Internal\Rows;
use Plumber\Database\Internal\Statements;
use Plumber\Database\Tests\Support\ScriptedDriver;
use Plumber\Database\Tests\Support\ScriptedPdo;

use function Plumber\Result\ok;

function statementsDb(?ScriptedPdo &$pdo = null, ?DriverInterface $driver = null): Database
{
    $pdo = new ScriptedPdo();
    $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, n INTEGER)');
    $pdo->exec('INSERT INTO t (id, n) VALUES (1, 10), (2, 20), (3, 30)');
    $db = new Database($driver ?? new Sqlite());
    new ReflectionProperty(Database::class, 'pdo')->setValue($db, $pdo);

    return $db;
}

/** @param list<Prepared>|null $entries */
function statementsEntries(Statements $statements): array
{
    return new ReflectionProperty(Statements::class, 'entries')->getValue($statements);
}

describe('statement reuse', function (): void {
    it('prepares a query once and executes it every time', function (): void {
        $db = statementsDb($pdo);

        foreach ([1, 2, 3, 1] as $id) {
            expect($db->fetchOne('SELECT n FROM t WHERE id = ?', [$id])->unwrap()->int('n'))->toBe($id * 10 % 40);
        }

        expect($pdo->prepares)->toBe(1)->and($pdo->executes)->toBe(4);
    });

    it('reuses the statement of execute(), and of fetchAll() and an iteration', function (): void {
        $db = statementsDb($pdo);

        $db->execute('UPDATE t SET n = ? WHERE id = ?', [1, 1])->unwrap();
        $db->execute('UPDATE t SET n = ? WHERE id = ?', [2, 1])->unwrap();
        expect($db->fetchAll('SELECT n FROM t ORDER BY id'))->toHaveCount(3);
        foreach ($db->query('SELECT n FROM t ORDER BY id') as $row) {
            break;
        }
        unset($row);
        expect($db->fetchAll('SELECT n FROM t ORDER BY id'))->toHaveCount(3);

        expect($pdo->prepares)->toBe(2)->and($db->fetchOne('SELECT n FROM t WHERE id = 1')->unwrap()->int('n'))->toBe(2);
    });

    it('binds the values of this call, not the last one', function (): void {
        $db = statementsDb($pdo);

        expect($db->fetchOne('SELECT ? AS a', ['first'])->unwrap()->string('a'))->toBe('first')
            ->and($db->fetchOne('SELECT ? AS a', ['second'])->unwrap()->string('a'))->toBe('second')
            ->and($db->fetchOne('SELECT ? AS a', [null])->unwrap()->isNull('a'))->toBeTrue()
            ->and($db->fetchOne('SELECT ? AS a', [7])->unwrap()->int('a'))->toBe(7)
            ->and($pdo->prepares)->toBe(1);
    });

    it('never runs a statement with the values a call with other parameters left bound', function (): void {
        $db = statementsDb($pdo);

        expect($db->fetchOne('SELECT ? AS a, ? AS b', [1, 2])->unwrap()->int('b'))->toBe(2)
            // SQLite reads an unbound placeholder as NULL; a reused statement would still hold the 2
            ->and($db->fetchOne('SELECT ? AS a, ? AS b', [1])->unwrap()->isNull('b'))->toBeTrue()
            ->and($db->fetchOne('SELECT :a AS a, :b AS b', ['a' => 1, 'b' => 2])->unwrap()->int('b'))->toBe(2)
            ->and($db->fetchOne('SELECT :a AS a, :b AS b', ['a' => 1])->unwrap()->isNull('b'))->toBeTrue()
            ->and($pdo->prepares)->toBe(4);
    });

    it('prepares a second statement while the first one still has an open result set', function (): void {
        $db = statementsDb($pdo);
        $outer = $db->query('SELECT n FROM t ORDER BY id');
        $seen = [];

        expect($outer->next()?->int('n'))->toBe(10);
        // the same query, started inside the first one's iteration
        foreach ($db->query('SELECT n FROM t ORDER BY id') as $inner) {
            $seen[] = $inner->int('n');
        }

        expect($seen)->toBe([10, 20, 30])
            ->and($outer->next()?->int('n'))->toBe(20)
            ->and($pdo->prepares)->toBe(2);

        $outer->close();
        (void) $db->fetchAll('SELECT n FROM t ORDER BY id');
        (void) $db->fetchAll('SELECT n FROM t ORDER BY id');

        expect($pdo->prepares)->toBe(2);
    });

    it('drops a statement that failed, and prepares it again', function (): void {
        $db = statementsDb($pdo);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        $pdo->nextExecuteFailure = new PDOException('boom');
        expect(fn() => $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]))->toThrow(PDOException::class, 'boom');
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        expect($pdo->prepares)->toBe(2);
    });

    it('drops a statement whose parameters could not be bound', function (): void {
        $db = statementsDb($pdo);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        expect(fn() => $db->fetchOne('SELECT n FROM t WHERE id = ?', [new stdClass()]))
            ->toThrow(InvalidArgumentException::class);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        expect($pdo->prepares)->toBe(2);
    });

    it('prepares a statement anew outside a transaction when a migration outdated its plan', function (): void {
        $db = statementsDb($pdo);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        $pdo->nextExecuteFailure = ScriptedPdo::cachedPlanChanged();

        expect($db->fetchOne('SELECT n FROM t WHERE id = ?', [2])->unwrap()->int('n'))->toBe(20)
            ->and($pdo->prepares)->toBe(2);
    });

    it('does not retry an outdated plan inside a transaction: it aborted it', function (): void {
        $db = statementsDb($pdo);
        (void) $db->execute('UPDATE t SET n = ? WHERE id = ?', [1, 1]);

        $pdo->nextExecuteFailure = ScriptedPdo::cachedPlanChanged();

        expect(fn() => $db->transaction(fn(Database $db) => $db->execute('UPDATE t SET n = ? WHERE id = ?', [2, 1])))
            ->toThrow(PDOException::class, 'cached plan must not change result type');
        expect($pdo->prepares)->toBe(1)
            ->and($db->execute('UPDATE t SET n = ? WHERE id = ?', [3, 1])->unwrap())->toBe(1)
            ->and($pdo->prepares)->toBe(2);
    });

    it('prepares a statement that returns rows anew inside a transaction, which a migration must not abort', function (): void {
        $db = statementsDb($pdo);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]); // kept
        $update = 'UPDATE t SET n = ? WHERE id = ?';
        (void) $db->execute($update, [1, 1]); // kept

        (void) $db->transaction(function (Database $db) use ($pdo, $update) {
            $prepares = $pdo->prepares;
            (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);
            expect($pdo->prepares)->toBe($prepares + 1);
            (void) $db->execute($update, [2, 1]); // no result columns: reused
            expect($pdo->prepares)->toBe($prepares + 1);

            return ok(1);
        });
        $prepares = $pdo->prepares;
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]); // the kept one, outside again

        expect($pdo->prepares)->toBe($prepares);
    });

    it('does not retry any other failure', function (): void {
        $db = statementsDb($pdo, new ScriptedDriver());
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        $pdo->nextExecuteFailure = ScriptedPdo::lost();

        expect(fn() => $db->fetchOne('SELECT n FROM t WHERE id = ?', [2]))->toThrow(PDOException::class);
        // the lost connection is dropped: the next query connects again
        expect($db->isConnected)->toBeFalse();
    });

    it('forgets its statements, and so lets the connection go, when the connection is dropped', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->fetchOne('SELECT 1 AS one WHERE ? = 1', [1]);
        $property = new ReflectionProperty(Database::class, 'pdo');
        $weak = WeakReference::create($property->getValue($db));

        expect($weak->get())->not->toBeNull();

        $db->disconnect();

        expect($weak->get())->toBeNull();
    });

    it('prepares again on a new connection', function (): void {
        $db = statementsDb($first);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        $second = new ScriptedPdo();
        $second->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, n INTEGER)');
        new ReflectionProperty(Database::class, 'pdo')->setValue($db, $second);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        expect($first->prepares)->toBe(1)->and($second->prepares)->toBe(1);
    });

    it('prepares again when the connection sat idle, which a server may have closed', function (): void {
        $db = statementsDb($pdo);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        $statements = new ReflectionProperty(Database::class, 'statements')->getValue($db);
        new ReflectionProperty(Statements::class, 'lastUsed')->setValue($statements, hrtime(true) - 6_000_000_000);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [1]);

        expect($pdo->prepares)->toBe(2);
    });

    it('keeps at most 32 statements, dropping the least recently used', function (): void {
        $db = statementsDb($pdo);
        $statements = new ReflectionProperty(Database::class, 'statements')->getValue($db);

        for ($i = 0; $i < 40; $i++) {
            (void) $db->fetchOne("SELECT n FROM t WHERE id = ? AND {$i} = {$i}", [1]);
        }

        expect(statementsEntries($statements))->toHaveCount(32);
        $prepares = $pdo->prepares;
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ? AND 39 = 39', [1]); // the newest: kept
        expect($pdo->prepares)->toBe($prepares);
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ? AND 0 = 0', [1]); // the oldest: gone
        expect($pdo->prepares)->toBe($prepares + 1);
    });

    it('keeps a statement that was used again longer than one that was not', function (): void {
        $db = statementsDb($pdo);

        for ($i = 0; $i < 32; $i++) {
            (void) $db->fetchOne("SELECT n FROM t WHERE id = ? AND {$i} = {$i}", [1]);
        }

        (void) $db->fetchOne('SELECT n FROM t WHERE id = ? AND 0 = 0', [1]); // moves to the end
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ? AND 99 = 99', [1]); // evicts 1, not 0
        $prepares = $pdo->prepares;
        (void) $db->fetchOne('SELECT n FROM t WHERE id = ? AND 0 = 0', [1]);

        expect($pdo->prepares)->toBe($prepares);
    });

    it('does not keep a statement when all 32 are in use', function (): void {
        $db = statementsDb($pdo);
        $statements = new ReflectionProperty(Database::class, 'statements')->getValue($db);
        $open = [];
        for ($i = 0; $i < 32; $i++) {
            $open[] = $db->query("SELECT n FROM t WHERE id = ? AND {$i} = {$i}", [1]);
        }

        expect($db->fetchOne('SELECT n FROM t WHERE id = ? AND 99 = 99', [2])->unwrap()->int('n'))->toBe(20)
            ->and(statementsEntries($statements))->toHaveCount(32)
            ->and(array_key_exists('SELECT n FROM t WHERE id = ? AND 99 = 99', statementsEntries($statements)))->toBeFalse();
    });

    it('does not keep a very long statement', function (): void {
        $db = statementsDb($pdo);
        $statements = new ReflectionProperty(Database::class, 'statements')->getValue($db);
        $sql = 'SELECT n FROM t WHERE id = ? /* ' . str_repeat('x', 4_096) . ' */';

        (void) $db->fetchOne($sql, [1]);
        (void) $db->fetchOne($sql, [1]);

        expect($pdo->prepares)->toBe(2)->and(statementsEntries($statements))->toBe([]);
    });

    it('keeps no data of a request: only the SQL text', function (): void {
        $db = statementsDb($pdo);
        $statements = new ReflectionProperty(Database::class, 'statements')->getValue($db);

        foreach (range(1, 500) as $id) {
            (void) $db->fetchOne('SELECT n FROM t WHERE id = ?', [$id]);
        }

        expect(array_keys(statementsEntries($statements)))->toBe(['SELECT n FROM t WHERE id = ?']);
    });
});

describe('Statements', function (): void {
    it('does not hand out a statement that failed to close its cursor', function (): void {
        $pdo = new ScriptedPdo();
        $statements = new Statements();
        $prepared = new Prepared($pdo->prepare('SELECT 1'), []);
        $statements->keep($pdo, 'SELECT 1', $prepared);
        $prepared->release();
        $prepared->broken = true; // what a closeCursor() that threw leaves

        expect($statements->take($pdo, 'SELECT 1', [], transacting: false))->toBeNull()
            ->and(statementsEntries($statements))->toBe([]);
    });

    it('does not hand out a busy statement, nor replace it', function (): void {
        $pdo = new ScriptedPdo();
        $statements = new Statements();
        $busy = new Prepared($pdo->prepare('SELECT 1'), []);
        $statements->keep($pdo, 'SELECT 1', $busy);

        expect($statements->take($pdo, 'SELECT 1', [], transacting: false))->toBeNull();

        $statements->keep($pdo, 'SELECT 1', new Prepared($pdo->prepare('SELECT 1'), []));

        expect(statementsEntries($statements)['SELECT 1'])->toBe($busy);
    });

    it('evicts only the statement it is given', function (): void {
        $pdo = new ScriptedPdo();
        $statements = new Statements();
        $kept = new Prepared($pdo->prepare('SELECT 1'), []);
        $statements->keep($pdo, 'SELECT 1', $kept);

        $statements->evict('SELECT 1', new Prepared($pdo->prepare('SELECT 1'), []));
        expect(statementsEntries($statements))->toHaveCount(1);

        $statements->evict('SELECT 1', $kept);
        expect(statementsEntries($statements))->toBe([]);
    });

    it('releases a Rows statement when the Rows is destroyed, abandoned or closed twice', function (): void {
        $pdo = new ScriptedPdo();
        $prepared = new Prepared($pdo->prepare('SELECT 1 AS n'), []);
        $prepared->statement->execute();
        $rows = new Rows($prepared->statement, $prepared);

        expect($prepared->busy)->toBeTrue();

        $rows->close();
        $rows->close();

        expect($prepared->busy)->toBeFalse()->and($prepared->broken)->toBeFalse()->and($pdo->closes)->toBe(1);
    });
});

describe('statement reuse and request data', function (): void {
    it('holds no value of a request once the statement is idle', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE blobs (id INTEGER PRIMARY KEY, body TEXT)');
        $round = static function (int $id, int $size) use ($db): void {
            $blob = str_repeat('x', $size);
            (void) $db->execute('INSERT INTO blobs (id, body) VALUES (?, ?)', [$id, $blob]);
            $row = $db->fetchOne('SELECT body FROM blobs WHERE id = ?', [$id])->unwrap();
            expect(strlen($row->string('body')))->toBe($size);
        };
        $round(0, 10); // prepares and keeps both statements, and runs every line once (coverage allocates on the first)

        $before = memory_get_usage();
        $round(1, 1_000_000);

        // a blob held by the cached statements would be 1 MB or more
        expect(memory_get_usage() - $before)->toBeLessThan(8_192);
    });

    it('holds no value after a query that was abandoned, or that bound named parameters', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE blobs (id INTEGER PRIMARY KEY, body TEXT)');
        $round = static function (int $id, int $size) use ($db): void {
            $blob = str_repeat('y', $size);
            (void) $db->execute('INSERT INTO blobs (id, body) VALUES (:id, :body)', ['id' => $id, 'body' => $blob]);
            foreach ($db->query('SELECT body FROM blobs WHERE body = :body', ['body' => $blob]) as $row) {
                break;
            }
        };
        $round(0, 10);

        $before = memory_get_usage();
        $round(1, 1_000_000);

        expect(memory_get_usage() - $before)->toBeLessThan(8_192);
    });

    it('still binds every value of the next run correctly', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE blobs (id INTEGER PRIMARY KEY, body TEXT, n INTEGER)');

        foreach ([[1, 'a', 10], [2, 'b', null], [3, 'c', 30]] as [$id, $body, $n]) {
            (void) $db->execute('INSERT INTO blobs (id, body, n) VALUES (?, ?, ?)', [$id, $body, $n]);
        }

        $rows = array_map(static fn($row) => $row->columns, $db->fetchAll('SELECT id, body, n FROM blobs ORDER BY id'));

        expect($rows)->toBe([
            ['id' => 1, 'body' => 'a', 'n' => 10],
            ['id' => 2, 'body' => 'b', 'n' => null],
            ['id' => 3, 'body' => 'c', 'n' => 30],
        ]);
    });
});
