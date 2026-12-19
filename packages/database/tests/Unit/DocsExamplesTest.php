<?php

declare(strict_types=1);

use DocsDatabase\EmailTaken;
use DocsDatabase\InsufficientFunds;
use DocsDatabase\Status;
use DocsDatabase\User;
use DocsDatabase\UserNotFound;
use DocsDatabase\Users;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Enum\SslMode;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Exception\InvalidConfiguration;
use Plumber\Database\Tests\Support\TimedDatabase;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\ok;

// The php blocks of docs/ (index, query and transactions), run as the pages show them, and the claims around them.
// The pages also import ResetDatabase and TransactionRetry from examples/app, which this package can't load: the
// reset() and retry claims are checked here on SQLite. The configuration claims are those of docs/reference/security.md
// too. Claims about MySQL or PostgreSQL only run in tests/Tls.

/**
 * The ```php blocks of a page, or of its section "## $section" (up to the next "## " heading).
 *
 * @return list<string>
 */
function databaseDocsBlocks(string $page, ?string $section = null): array
{
    $markdown = (string) file_get_contents(__DIR__ . "/../../docs/{$page}");
    if ($section !== null) {
        preg_match('/^## ' . preg_quote($section, '/') . '$(.*?)(?=^## |\z)/ms', $markdown, $match);
        $markdown = $match[1] ?? '';
    }

    preg_match_all('/^```php\n(.*?)^```$/ms', $markdown, $blocks);

    return $blocks[1];
}

/**
 * Runs a page's code in the DocsDatabase namespace, which holds the types the pages name, with $vars in scope.
 *
 * @param array<string, mixed> $vars
 *
 * @return array<string, mixed> the variables the code leaves
 */
function databaseDocsRun(string $code, array $vars = []): array
{
    databaseDocsTypes();
    extract($vars);
    eval(
        'namespace DocsDatabase; use Plumber\Database\Contract\DatabaseInterface; use Plumber\Result\Result; '
        . 'use Plumber\Database\Error\{ConstraintViolation, LockNotAcquired, RowNotFound}; '
        . $code
    );

    return get_defined_vars();
}

/**
 * The types the pages name, and Users: the repository of the query page, built from its hydrator, find() and add()
 * blocks as they are written.
 */
function databaseDocsTypes(): void
{
    if (class_exists(Users::class)) {
        return;
    }

    [$hydrate] = databaseDocsBlocks('query.md', 'Reading rows');
    [$find, $add] = databaseDocsBlocks('query.md', 'Errors and defects');
    preg_match('/^(private static function hydrate.*?^})\n+(.*)$/ms', $hydrate, $parts);

    eval(strtr(
        <<<'PHP'
            namespace DocsDatabase;

            use Plumber\Database\Contract\DatabaseInterface;
            use Plumber\Database\Error\{ConstraintViolation, RowNotFound};
            use Plumber\Database\ValueObject\Row;
            use Plumber\Result\Result;

            enum Status: string
            {
                case Active = 'active';
                case Banned = 'banned';
            }

            final readonly class User
            {
                public function __construct(
                    public int $id,
                    public string $email,
                    public Status $status,
                    public ?string $nickname,
                ) {}
            }

            final readonly class UserNotFound
            {
                public function __construct(public int $id) {}
            }

            final readonly class EmailTaken
            {
                public function __construct(public string $email) {}
            }

            final readonly class InsufficientFunds
            {
                public function __construct(public int $account) {}
            }

            final readonly class Users
            {
                public function __construct(private DatabaseInterface $db) {}

            {find}

            {add}

            {hydrate}

                /** @return list<User> */
                public function page(DatabaseInterface $db, string $sql, int $afterId): array
                {
            {usage}

                    return $users;
                }
            }
            PHP,
        ['{find}' => $find, '{add}' => $add, '{hydrate}' => $parts[1], '{usage}' => $parts[2]],
    ));
}

describe('the documented quick start', function (): void {
    it('prints what its comments say, run as it is', function (): void {
        $blocks = databaseDocsBlocks('index.md', 'Quick start');

        ob_start();
        eval(implode("\n", $blocks));
        $out = (string) ob_get_clean();

        expect($blocks)->toHaveCount(2)
            ->and($out)->toBe("23000\nada@example.com\nbool(true)\n");
    });
});

describe('the documented configuration', function (): void {
    it('names a required variable left unset, or one it cannot use, never its value', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => 'secret'];

        expect(static fn() => MySql::fromEnvironment(['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app']))->toThrow(
            InvalidConfiguration::class,
            'Set the DB_PASSWORD environment variable.',
        );
        expect(static fn() => MySql::fromEnvironment(['DB_HOST' => 'db;sslmode=disable'] + $env))->toThrow(
            InvalidConfiguration::class,
            'The DB_HOST environment variable must not contain ";" or NUL bytes.',
        );
        expect(static fn() => Sqlite::fromEnvironment([]))->toThrow(
            InvalidConfiguration::class,
            'Set the DB_PATH environment variable.',
        );
        expect(MySql::fromEnvironment($env)->dsn)->toBe('mysql:host=localhost;port=3306;dbname=app;charset=utf8mb4');
    });

    it('turns TLS on with DB_SSL_CA, verify-full on PostgreSQL, and leaves PostgreSQL to libpq without it', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => ''];

        expect(Postgres::fromEnvironment($env + ['DB_SSL_CA' => '/etc/ssl/db-ca.pem'])->sslMode)->toBe(SslMode::VerifyFull)
            ->and(Postgres::fromEnvironment($env)->sslMode)->toBeNull()
            ->and(MySql::fromEnvironment($env + ['DB_SSL_CA' => '/etc/ssl/db-ca.pem'])->attributes)
            ->toHaveKey(Pdo\Mysql::ATTR_SSL_CA)
            ->and(MySql::fromEnvironment($env)->attributes)->not->toHaveKey(Pdo\Mysql::ATTR_SSL_CA);
    });

    it('connects without TLS only to this machine, unless DB_SSLMODE=disable trusts the network', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => ''];
        $remote = $env + ['DB_HOST' => 'db.example.net'];

        foreach ([MySql::class, Postgres::class] as $driver) {
            expect(static fn() => $driver::fromEnvironment($remote))
                ->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable to the CA bundle')
                ->and($driver::fromEnvironment($remote + ['DB_SSLMODE' => 'disable'])->host)->toBe('db.example.net')
                ->and($driver::fromEnvironment($env + ['DB_HOST' => '127.0.0.1'])->host)->toBe('127.0.0.1')
                ->and($driver::fromEnvironment($env + ['DB_HOST' => '::1'])->host)->toBe('::1')
                ->and(new $driver('app', 'app', '', host: 'db.example.net')->host)->toBe('db.example.net');
        }

        expect(Postgres::fromEnvironment($env + ['DB_HOST' => '/var/run/postgresql'])->sslMode)->toBeNull()
            ->and(static fn() => Postgres::fromEnvironment($remote + ['DB_SSL_CA' => '/ca.pem', 'DB_SSLMODE' => 'disable']))
            ->toThrow(InvalidConfiguration::class, 'must not be disable next to DB_SSL_CA')
            ->and(static fn() => MySql::fromEnvironment($remote + ['DB_SSL_CA' => '/ca.pem', 'DB_SSLMODE' => 'disable']))
            ->toThrow(InvalidConfiguration::class, 'must not be disable next to DB_SSL_CA')
            ->and(MySql::fromEnvironment($remote + ['DB_SSL_CA' => '/ca.pem', 'DB_SSLMODE' => 'verify'])->sslCa)->toBe('/ca.pem')
            ->and(fn() => MySql::fromEnvironment($remote + ['DB_SSLMODE' => 'verify']))
            ->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable.');

        // libpq's PGHOSTADDR, read from the process environment, decides where it connects
        $previous = getenv('PGHOSTADDR', true);
        putenv('PGHOSTADDR=10.0.0.5');
        try {
            expect(static fn() => Postgres::fromEnvironment($env + ['DB_HOST' => '127.0.0.1']))
                ->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable to the CA bundle');
        } finally {
            putenv($previous === false ? 'PGHOSTADDR' : "PGHOSTADDR={$previous}");
        }
    });

    it('connects on the first query, and gives a server 10 seconds to accept the connection', function (): void {
        $db = new Database(new Sqlite());

        expect($db->isConnected)->toBeFalse();

        (void) $db->fetchAll('SELECT 1');

        expect($db->isConnected)->toBeTrue()
            ->and(new MySql('app', 'app', '')->attributes[PDO::ATTR_TIMEOUT])->toBe(10)
            ->and(new Postgres('app', 'app', '')->attributes[PDO::ATTR_TIMEOUT])->toBe(10);
    });
});

describe('the documented session state of a worker', function (): void {
    it('keeps a temporary table across reset(), which rolls back a raw BEGIN, and loses it on a new connection', function (): void {
        $db = new Database(new Sqlite());

        (void) $db->execute('CREATE TEMP TABLE cart (item TEXT)');
        (void) $db->execute('BEGIN');
        (void) $db->execute("INSERT INTO cart VALUES ('book')");
        $db->reset();

        expect($db->fetchAll('SELECT * FROM cart'))->toBe([]);

        $db->disconnect();

        expect(static fn() => $db->fetchAll('SELECT * FROM cart'))->toThrow(PDOException::class, 'no such table: cart');
    });
});

describe('the documented queries', function (): void {
    beforeEach(function (): void {
        databaseDocsTypes();
        $this->db = new Database(new Sqlite());
        $this->db->script(
            "CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'active', nickname TEXT)",
        );
        $this->users = new Users($this->db);
    });

    it('maps a taken email and a missing row to the errors of the repository', function (): void {
        expect($this->users->add('ada@example.com')->unwrap())->toBe(1)
            ->and($this->users->add('ada@example.com')->unwrapErr())->toEqual(new EmailTaken('ada@example.com'))
            ->and($this->users->find(1)->unwrap())->toEqual(new User(1, 'ada@example.com', Status::Active, null))
            ->and($this->users->find(99)->unwrapErr())->toEqual(new UserNotFound(99));
    });

    it('hydrates a page of rows, and refuses to encode a Row', function (): void {
        (void) $this->users->add('ada@example.com');
        (void) $this->users->add('bob@example.com');
        (void) $this->db->execute("UPDATE users SET status = 'banned', nickname = 'bob' WHERE id = 2");

        expect($this->users->page($this->db, 'SELECT * FROM users WHERE id > :after ORDER BY id', 0))->toEqual([
            new User(1, 'ada@example.com', Status::Active, null),
            new User(2, 'bob@example.com', Status::Banned, 'bob'),
        ]);
        expect(fn() => json_encode($this->db->fetchOne('SELECT * FROM users')->unwrap()))->toThrow(
            LogicException::class,
            'Map the Row to a type of your own',
        );
    });

    it('reads columns with typed getters, which throw for a missing column or another type', function (): void {
        $row = $this->db->fetchOne("SELECT 'ada' AS name, 1 AS id, 2 AS id")->unwrap();

        expect($row->columns)->toBe(['name' => 'ada', 'id' => 2]) // the last of two equal names wins
            ->and(static fn() => $row->int('name'))->toThrow(LogicException::class, 'Column name holds string, not an int.')
            ->and(static fn() => $row->string('nme'))->toThrow(LogicException::class, 'The row has no column nme.');
    });

    it('marks every method but script() #[\NoDiscard], and counts the rows an UPDATE matched', function (): void {
        $discardable = static fn(string $method): bool => new ReflectionMethod(DatabaseInterface::class, $method)
            ->getAttributes(NoDiscard::class) !== [];
        (void) $this->users->add('ada@example.com');

        expect(array_filter(['fetchOne', 'fetchAll', 'query', 'execute', 'lastInsertId'], $discardable))->toHaveCount(5)
            ->and($discardable('script'))->toBeFalse()
            ->and($this->db->execute("UPDATE users SET email = 'ada@example.com' WHERE id = 1")->unwrap())->toBe(1);
    });

    it('refuses parameters that could bind the wrong value before the query runs', function (array $params): void {
        expect(fn() => $this->db->fetchAll('SELECT * FROM users WHERE id = :id', $params))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        'list and named keys mixed' => [['id' => 1, 2]],
        'a name given twice' => [['id' => 1, ':id' => 1]],
        'a value without a placeholder' => [['x' => 1]],
        'a value of another type' => [['id' => new DateTimeImmutable()]],
    ]);

    it('binds a placeholder left without a value as NULL on SQLite', function (): void {
        expect($this->db->fetchOne('SELECT :a IS NULL AS missing')->unwrap()->int('missing'))->toBe(1);
    });

    it('runs only the first of two statements on SQLite, and a whole schema through script()', function (): void {
        $schema = 'CREATE TABLE a (x INTEGER); CREATE TABLE b (x INTEGER)';
        $tables = static fn(Database $db): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            $db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"),
        );
        $one = new Database(new Sqlite());
        (void) $one->execute($schema);
        $all = new Database(new Sqlite());
        $all->script($schema);

        expect($tables($one))->toBe(['a'])
            ->and($tables($all))->toBe(['a', 'b']);
    });

    it('sorts by a key the client picks only through match, and finds %, _ and ! literally', function (): void {
        [$sorted, $search] = databaseDocsBlocks('query.md', 'Writing SQL');
        $db = new Database(new Sqlite());
        $db->script(<<<'SQL'
            CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL, created_at TEXT NOT NULL);
            INSERT INTO products (name, created_at) VALUES
              ('Model 500', '2026-01-03'), ('Discount 50%', '2026-01-01'), ('snake_case', '2026-01-02'),
              ('snakeXcase', '2026-01-04'), ('Bang!', '2026-01-05');
            SQL);
        $sort = static fn(string $sort): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            databaseDocsRun($sorted, ['db' => $db, 'sort' => $sort])['rows'],
        );
        $find = static fn(string $term): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            databaseDocsRun($search, ['db' => $db, 'term' => $term])['rows'],
        );

        expect($sort('name'))->toBe(['Bang!', 'Discount 50%', 'Model 500', 'snakeXcase', 'snake_case'])
            ->and($sort('newest'))->toBe(['Bang!', 'snakeXcase', 'Model 500', 'snake_case', 'Discount 50%'])
            ->and($sort('name; DROP TABLE products'))->toBe(['Model 500', 'Discount 50%', 'snake_case', 'snakeXcase', 'Bang!'])
            ->and($sort('id DESC'))->toBe($sort('anything'))
            ->and($find('50%'))->toBe(['Discount 50%'])
            ->and($find('_'))->toBe(['snake_case'])
            ->and($find('%'))->toBe(['Discount 50%'])
            ->and($find('!'))->toBe(['Bang!'])
            ->and($find('!_'))->toBe([])
            ->and($find('snake'))->toBe(['snake_case', 'snakeXcase']);
    });

    it('throws for an id to read before any INSERT', function (): void {
        expect(static fn() => new Database(new Sqlite())->lastInsertId())->toThrow(
            LogicException::class,
            'No generated id to read',
        );
    });

    it('throws a violation of INSERT … RETURNING, which ConstraintViolation::from() turns into the violation', function (): void {
        $db = $this->db;
        $insert = static fn(): Result => $db->fetchOne('INSERT INTO users (email) VALUES (?) RETURNING id', ['a@b.c']);
        (void) $insert();
        $thrown = null;

        try {
            (void) $insert();
        } catch (PDOException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(PDOException::class)
            ->and(ConstraintViolation::from($thrown)?->sqlState)->toBe('23000')
            ->and(ConstraintViolation::from(new PDOException('no such table')))->toBeNull();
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

describe('the documented transactions', function (): void {
    it('moves money in one transaction, and rolls an overdraft back as Err(InsufficientFunds)', function (): void {
        $db = new Database(new Sqlite());
        $db->script('CREATE TABLE accounts (id INTEGER PRIMARY KEY, balance INTEGER NOT NULL CHECK (balance >= 0))');
        (void) $db->execute('INSERT INTO accounts (id, balance) VALUES (1, 100), (2, 0)');
        [$transfer] = databaseDocsBlocks('transactions.md', 'Transactions');
        $balances = static fn(): array => array_map(
            static fn(Row $row): int => $row->int('balance'),
            $db->fetchAll('SELECT balance FROM accounts ORDER BY id'),
        );

        $done = databaseDocsRun($transfer, ['db' => $db, 'amount' => 30, 'from' => 1, 'to' => 2]);

        expect($done['result']->unwrap())->toBe(1)
            ->and($balances())->toBe([70, 30]);

        $overdraft = databaseDocsRun($transfer, ['db' => $db, 'amount' => 500, 'from' => 1, 'to' => 2]);

        expect($overdraft['result']->unwrapErr())->toEqual(new InsufficientFunds(1))
            ->and($balances())->toBe([70, 30]);
    });

    it('rolls back and throws for a work that forgets its return, a nested transaction and a failing COMMIT', function (): void {
        $db = new Database(new Sqlite());
        $db->script(
            'CREATE TABLE p (id INTEGER PRIMARY KEY); CREATE TABLE c (p INTEGER REFERENCES p (id) DEFERRABLE INITIALLY DEFERRED)',
        );

        expect(static fn() => $db->transaction(static function (DatabaseInterface $db): void {
            (void) $db->execute('INSERT INTO p VALUES (1)');
        }))->toThrow(TypeError::class);
        expect(static fn() => $db->transaction(
            static fn(DatabaseInterface $db): Result => $db->transaction(static fn(): Result => ok(null)),
        ))->toThrow(LogicException::class, 'Transactions cannot be nested.');
        expect(static fn() => $db->lock('job', static function (DatabaseInterface $db): Result {
            $db->reset();

            return ok(null);
        }))->toThrow(LogicException::class, "Can't reset inside a transaction or a lock");
        expect(static fn() => $db->transaction(
            static fn(DatabaseInterface $db): Result => $db->execute('INSERT INTO c VALUES (1)'),
        ))->toThrow(PDOException::class, 'FOREIGN KEY constraint failed');
        expect($db->fetchAll('SELECT * FROM p'))->toBe([])
            ->and($db->fetchAll('SELECT * FROM c'))->toBe([]);
    });

    it('rolls back to a savepoint after a failed statement, and commits the rest', function (): void {
        $db = new Database(new Sqlite());
        $db->script(<<<'SQL'
            CREATE TABLE badges (user_id INTEGER, name TEXT, UNIQUE (user_id, name));
            CREATE TABLE users (id INTEGER PRIMARY KEY, onboarded INTEGER NOT NULL DEFAULT 0);
            INSERT INTO users (id) VALUES (7);
            SQL);
        $onboard = static fn(): Result => $db->transaction(static function (DatabaseInterface $db): Result {
            (void) $db->execute('SAVEPOINT s');
            $badge = $db->execute('INSERT INTO badges (user_id, name) VALUES (7, ?)', ['early']);
            (void) $db->execute($badge->isOk() ? 'RELEASE SAVEPOINT s' : 'ROLLBACK TO SAVEPOINT s');

            return $db->execute('UPDATE users SET onboarded = 1 WHERE id = 7');
        });

        expect($onboard()->unwrap())->toBe(1)
            ->and($onboard()->unwrap())->toBe(1) // the second badge insert fails, the update still commits
            ->and($db->fetchAll('SELECT * FROM badges'))->toHaveCount(1);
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
                    $busy = [$e->getCode(), $e->errorInfo[1] ?? null];
                }
                $waited = (hrtime(true) - $start) / 1e9;

                return ok(null);
            })->unwrap();

            expect($busy)->toBe(['HY000', 5])
                ->and($waited)->toBeLessThan(1.0) // not the 5 s of PDO::ATTR_TIMEOUT
                ->and($reader->transaction($readThenWrite)->unwrap())->toBe(1); // the retry, once the writer is done
        } finally {
            $writer->disconnect();
            $reader->disconnect();
            @unlink($path);
        }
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

    it('runs the cleanup under the lock, and skips the run while another connection holds it', function (): void {
        $path = sys_get_temp_dir() . '/plumber-lock-' . getmypid() . '.sqlite';
        $db = new Database(new Sqlite($path));
        $other = new Database(new Sqlite($path));
        [$cleanup] = databaseDocsBlocks('transactions.md', 'Locks');
        $cleanup = str_replace('timeout: 5', 'timeout: 0', $cleanup); // the same run, without waiting 5 seconds
        try {
            $db->script("CREATE TABLE sessions (expires TEXT); INSERT INTO sessions VALUES ('2026-01-01'), ('2026-01-03')");

            $skipped = $other->lock('nightly-report', static fn(): Result => ok(
                databaseDocsRun($cleanup, ['db' => $db, 'now' => '2026-01-02']),
            ))->unwrap();
            $ran = databaseDocsRun($cleanup, ['db' => $db, 'now' => '2026-01-02']);

            expect($skipped['result']->unwrapErr())->toBeInstanceOf(LockNotAcquired::class)
                ->and($ran['result']->unwrap())->toBe(1)
                ->and($db->fetchAll('SELECT * FROM sessions'))->toHaveCount(1);
        } finally {
            $db->disconnect();
            $other->disconnect();
            @unlink($path);
        }
    });
});
