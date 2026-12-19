<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Enum\SslMode;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\ok;

/*
 * Against the TLS-only servers of ./compose.yaml, with the certificates of ./certs.sh. Run them with ./run.sh
 * (see README.md); without PLUMBER_DATABASE_TLS=1 they are skipped, so `composer test` never needs the servers.
 *
 * The first half checks the TLS settings. The second ("Against a real server") runs what the unit tests can only
 * fake with SQLite: the lock SQL, a connection the server kills, SQLSTATEs, lastInsertId() and PDO's own errors.
 */

function databaseTlsCert(string $name): string
{
    return __DIR__ . "/certs/{$name}.crt";
}

function databaseTlsMySql(?string $ca, string $host = '127.0.0.1', array $options = []): Database
{
    return new Database(new MySql('app', 'app', 'secret', host: $host, port: 13_306, options: $options, sslCa: $ca));
}

function databaseTlsPostgres(?SslMode $mode, ?string $ca, string $host = 'localhost'): Database
{
    return new Database(new Postgres('app', 'app', 'secret', host: $host, port: 15_432, sslMode: $mode, sslRootCert: $ca));
}

function databaseTlsOne(Database $db): int
{
    return $db->fetchOne('SELECT 1 AS one')->unwrap()->int('one');
}

beforeEach(function (): void {
    if (getenv('PLUMBER_DATABASE_TLS') !== '1') {
        $this->markTestSkipped('needs the TLS servers: packages/database/tests/Tls/run.sh');
    }
});

describe('MySql over TLS', function (): void {
    it('connects over TLS when given the CA bundle, from the constructor or DB_SSL_CA', function (): void {
        $env = [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '13306',
            'DB_DATABASE' => 'app',
            'DB_USERNAME' => 'app',
            'DB_PASSWORD' => 'secret',
            'DB_SSL_CA' => databaseTlsCert('ca'),
        ];

        foreach ([databaseTlsMySql(databaseTlsCert('ca')), new Database(MySql::fromEnvironment($env))] as $db) {
            expect($db->fetchOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->unwrap()->string('Value'))->not->toBe('');
        }
    });

    it('sends nothing in plain text without a CA bundle: the TLS-only server refuses it', function (): void {
        expect(fn() => databaseTlsOne(databaseTlsMySql(null)))
            ->toThrow(PDOException::class, 'insecure transport are prohibited');
    });

    it('refuses a server certificate signed by another CA', function (): void {
        expect(fn() => databaseTlsOne(databaseTlsMySql(databaseTlsCert('rogue-ca'))))
            ->toThrow(PDOException::class, 'Cannot connect to MySQL using SSL');
    });

    it('refuses a server certificate that names another host', function (): void {
        // the certificate names 127.0.0.1 only; ::1 reaches the same server
        expect(fn() => databaseTlsOne(databaseTlsMySql(databaseTlsCert('ca'), host: '::1')))
            ->toThrow(PDOException::class, 'Cannot connect to MySQL using SSL');

        // the same connection without the check goes through: the host name was the only problem
        $unchecked = databaseTlsMySql(databaseTlsCert('ca'), host: '::1', options: [
            Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
        ]);
        expect(databaseTlsOne($unchecked))->toBe(1);
    });
});

describe('Postgres over TLS', function (): void {
    it('connects with verify-full, from the constructor or DB_SSLMODE and DB_SSL_CA', function (): void {
        $env = [
            'DB_HOST' => 'localhost',
            'DB_PORT' => '15432',
            'DB_DATABASE' => 'app',
            'DB_USERNAME' => 'app',
            'DB_PASSWORD' => 'secret',
            'DB_SSLMODE' => 'verify-full',
            'DB_SSL_CA' => databaseTlsCert('ca'),
        ];

        foreach ([
            databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca')),
            new Database(Postgres::fromEnvironment($env)),
        ] as $db) {
            expect($db->fetchOne('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()')->unwrap()->bool('ssl'))
                ->toBeTrue();
        }
    });

    it('refuses with verify-full a certificate that names another host; verify-ca only checks the CA', function (): void {
        // the certificate names localhost only
        expect(fn() => databaseTlsOne(databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca'), '127.0.0.1')))
            ->toThrow(PDOException::class, 'does not match host')
            ->and(databaseTlsOne(databaseTlsPostgres(SslMode::VerifyCa, databaseTlsCert('ca'), '127.0.0.1')))
            ->toBe(1);
    });

    it('refuses a server certificate signed by another CA', function (): void {
        expect(fn() => databaseTlsOne(databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('rogue-ca'))))
            ->toThrow(PDOException::class, 'certificate verify failed');
    });

    it('is refused by the server without encryption', function (): void {
        expect(fn() => databaseTlsOne(databaseTlsPostgres(SslMode::Disable, null, '127.0.0.1')))
            ->toThrow(PDOException::class, 'no encryption');
    });
});

dataset('real servers', ['mysql', 'postgres']);

function databaseTlsServer(string $server): Database
{
    return $server === 'mysql'
        ? databaseTlsMySql(databaseTlsCert('ca'))
        : databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca'));
}

/** The id the server gives this connection, to tell a new connection from the old one. */
function databaseTlsBackend(Database $db, string $server): int
{
    $sql = $server === 'mysql' ? 'SELECT CONNECTION_ID() AS id' : 'SELECT pg_backend_pid() AS id';

    return $db->fetchOne($sql)->unwrap()->int('id');
}

/** Ends the connection with $id from another one, and waits until the server has let go of it. */
function databaseTlsKill(string $server, int $id): void
{
    $admin = databaseTlsServer($server);
    (void) $admin->fetchAll(
        $server === 'mysql' ? "KILL CONNECTION {$id}" : 'SELECT pg_terminate_backend(?)',
        $server === 'mysql' ? [] : [$id],
    );
    $alive = $server === 'mysql'
        ? 'SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID = ?'
        : 'SELECT COUNT(*) AS n FROM pg_stat_activity WHERE pid = ?';

    for ($try = 0; $try < 100 && $admin->fetchOne($alive, [$id])->unwrap()->int('n') > 0; ++$try) {
        usleep(20_000);
    }
}

describe('Against a real server', function (): void {
    it('refuses a lock another connection holds, and grants it after the release', function (string $server): void {
        $name = uniqid('job-', true);
        $second = databaseTlsServer($server);

        $result = databaseTlsServer($server)->lock($name, function () use ($second, $name): mixed {
            expect($second->lock($name, fn(): mixed => ok(null))->unwrapErr())->toBeInstanceOf(LockNotAcquired::class);

            return ok('held');
        });

        expect($result->unwrap())->toBe('held')
            ->and($second->lock($name, fn(): mixed => ok('granted'))->unwrap())->toBe('granted');
    })->with('real servers');

    it('reports a UNIQUE violation as Err(ConstraintViolation) with SQLSTATE 23', function (string $server): void {
        $db = databaseTlsServer($server);
        $db->execute('CREATE TEMPORARY TABLE accounts (email VARCHAR(50) NOT NULL UNIQUE)')->unwrap();
        $db->execute('INSERT INTO accounts (email) VALUES (?)', ['a@x.io'])->unwrap();

        $violation = $db->execute('INSERT INTO accounts (email) VALUES (?)', ['a@x.io'])->unwrapErr();

        expect($violation)->toBeInstanceOf(ConstraintViolation::class)
            ->and($violation->sqlState)->toStartWith('23');
    })->with('real servers');

    // The LIKE search of the docs (query.md and the skill): `ESCAPE '!'` on every server; MySQL can't parse '\'
    it('finds %, _ and ! literally with ESCAPE \'!\', and MySQL refuses ESCAPE \'\\\'', function (string $server): void {
        $db = databaseTlsServer($server);
        $db->execute('CREATE TEMPORARY TABLE products (name VARCHAR(20) NOT NULL)')->unwrap();
        foreach (['Model 500', 'Discount 50%', 'snake_case', 'snakeXcase', 'Bang!'] as $name) {
            $db->execute('INSERT INTO products (name) VALUES (?)', [$name])->unwrap();
        }
        $find = fn(string $term): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            $db->fetchAll("SELECT name FROM products WHERE name LIKE ? ESCAPE '!'", [
                '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%',
            ]),
        );

        expect($find('50%'))->toBe(['Discount 50%'])
            ->and($find('_'))->toBe(['snake_case'])
            ->and($find('!'))->toBe(['Bang!']);

        $backslash = fn(): array => $db->fetchAll("SELECT name FROM products WHERE name LIKE ? ESCAPE '\\'", ['%!%']);
        $server === 'mysql'
            ? expect($backslash)->toThrow(PDOException::class, 'SQL syntax')
            : expect($backslash())->toHaveCount(1);
    })->with('real servers');

    it('counts the rows an UPDATE matched, even when it changes none', function (string $server): void {
        $db = databaseTlsServer($server);
        $db->execute('CREATE TEMPORARY TABLE people (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL)')->unwrap();
        $db->execute('INSERT INTO people (id, name) VALUES (1, ?)', ['ann'])->unwrap();
        $rename = fn(int $id, string $name): int => $db
            ->execute('UPDATE people SET name = ? WHERE id = ?', [$name, $id])
            ->unwrap();

        expect($rename(1, 'ann'))->toBe(1) // matched, though MySQL changes nothing
            ->and($rename(1, 'anna'))->toBe(1)
            ->and($rename(2, 'bo'))->toBe(0);
    })->with('real servers');

    it('rolls back a recovered failure PostgreSQL aborted instead of returning an Ok, and commits on MySQL', function (
        string $server,
        bool $aborts,
    ): void {
        $db = databaseTlsServer($server);
        $db->execute('CREATE TEMPORARY TABLE members (email VARCHAR(50) NOT NULL UNIQUE)')->unwrap();
        $db->execute('INSERT INTO members (email) VALUES (?)', ['dup'])->unwrap();
        $recover = fn(Database $db): Result => $db
            ->execute('INSERT INTO members (email) VALUES (?)', ['first'])
            ->andThen(fn(): Result => $db->execute('INSERT INTO members (email) VALUES (?)', ['dup']))
            ->catch(ConstraintViolation::class, fn(): Result => ok(0));

        if ($aborts) {
            expect(fn() => $db->transaction($recover))->toThrow(PDOException::class, 'current transaction is aborted');
        } else {
            expect($db->transaction($recover)->unwrap())->toBe(0);
        }

        $emails = array_map(
            fn($row): string => $row->string('email'),
            $db->fetchAll('SELECT email FROM members ORDER BY email'),
        );
        expect($emails)->toBe($aborts ? ['dup'] : ['dup', 'first']);
    })->with([
        'mysql' => ['mysql', false],
        'postgres' => ['postgres', true],
    ]);

    it('rolls back instead of returning an Ok when a recovered failure of any path aborted the transaction', function (
        string $path,
    ): void {
        $db = databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca'));
        $db->execute('CREATE TEMPORARY TABLE members (email VARCHAR(50) NOT NULL UNIQUE)')->unwrap();
        $db->execute('INSERT INTO members (email) VALUES (?)', ['dup'])->unwrap();
        $db->execute('CREATE TEMPORARY SEQUENCE ticket')->unwrap();
        $failing = 'SELECT 1 / (? - ?) AS n';
        $fail = match ($path) {
            'fetchOne' => fn() => $db->fetchOne($failing, [1, 1]),
            'fetchAll' => fn() => $db->fetchAll($failing, [1, 1]),
            'Rows::all' => fn() => $db->query($failing, [1, 1])->all(),
            'Rows::next' => fn() => $db->query($failing, [1, 1])->next(),
            'Rows iteration' => function () use ($db, $failing): void {
                foreach ($db->query($failing, [1, 1]) as $_) {
                    // never reached
                }
            },
            'lastInsertId' => fn() => $db->lastInsertId('ticket'), // currval() before any nextval()
        };

        $recover = function (Database $db) use ($fail): Result {
            $db->execute('INSERT INTO members (email) VALUES (?)', ['first'])->unwrap();

            try {
                $fail();
            } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
                // recovered from: the work still returns an Ok
            }

            return ok('recovered');
        };

        expect(fn() => $db->transaction($recover))->toThrow(PDOException::class, 'current transaction is aborted');
        expect(
            array_map(fn($row): string => $row->string('email'), $db->fetchAll('SELECT email FROM members')),
        )->toBe(['dup']);
    })->with(['fetchOne', 'fetchAll', 'Rows::all', 'Rows::next', 'Rows iteration', 'lastInsertId']);

    it('resets the session of a PostgreSQL worker between requests, and says what it leaves', function (): void {
        $db = databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca'));
        $admin = databaseTlsPostgres(SslMode::VerifyFull, databaseTlsCert('ca'));
        $role = 'reset_' . bin2hex(random_bytes(4));
        $admin->execute("CREATE ROLE {$role} SUPERUSER")->unwrap();
        $show = fn(string $sql): string => $db->fetchOne($sql)->unwrap()->string('v');
        $backend = fn(): int => databaseTlsBackend($db, 'postgres');
        $held = fn(): bool => $admin->lock('reset-job', fn(): Result => ok(1))->isErr();

        try {
            // what request 1 leaves behind
            (void) $db->execute('SET search_path = pg_catalog');
            (void) $db->execute("SET TIME ZONE 'Asia/Tokyo'");
            (void) $db->execute("SET lc_messages = 'C'");
            (void) $db->execute("SELECT set_config('app.tenant', '7', false)");
            (void) $db->execute('CREATE TEMPORARY TABLE cart (item TEXT)');
            (void) $db->execute("SET SESSION AUTHORIZATION {$role}");
            (void) $db->execute('PREPARE leftover AS SELECT 1');
            (void) $db->execute("SELECT pg_advisory_lock(hashtextextended('reset-job', 0))");
            (void) $db->execute('LISTEN reset_channel');
            (void) $db->execute('BEGIN');
            (void) $db->execute('DECLARE kept CURSOR WITH HOLD FOR SELECT 1');
            (void) $db->execute('COMMIT');
            $sql = 'SELECT 1 + ? AS v';
            expect($db->fetchOne($sql, [1])->unwrap()->int('v'))->toBe(2); // kept as a prepared statement
            $before = $backend();
            expect($held())->toBeTrue();

            $db->reset();

            // reset
            expect($show("SELECT current_setting('search_path') AS v"))->toBe('"$user", public')
                ->and($show("SELECT current_setting('timezone') AS v"))->toBe('UTC')
                ->and($show("SELECT current_setting('lc_messages') AS v"))->not->toBe('C')
                ->and($show("SELECT current_setting('app.tenant', true) AS v"))->toBe('')
                ->and($show('SELECT session_user AS v'))->toBe('app')
                ->and($show('SELECT current_user AS v'))->toBe('app')
                ->and($show('SELECT COUNT(*)::text AS v FROM pg_cursors WHERE name = \'kept\''))->toBe('0')
                ->and($show('SELECT COUNT(*)::text AS v FROM pg_listening_channels()'))->toBe('0')
                ->and($held())->toBeFalse();

            // not reset: the same connection, so the temp table and the prepared statements are still there
            expect($backend())->toBe($before)
                ->and($show("SELECT COUNT(*)::text AS v FROM pg_prepared_statements WHERE name = 'leftover'"))->toBe('1')
                ->and($db->fetchAll('SELECT * FROM cart'))->toBe([])
                ->and($db->fetchOne($sql, [2])->unwrap()->int('v'))->toBe(3);
        } finally {
            $db->disconnect(); // the temporary table it made as the role goes with the session
            $admin->execute("DROP ROLE {$role}")->unwrap();
        }
    });

    it('rolls back a transaction the app began with a raw BEGIN (MySQL refuses to prepare one)', function (): void {
        $server = 'postgres';
        $db = databaseTlsServer($server);
        $db->execute('CREATE TABLE IF NOT EXISTS reset_raw (id INT)')->unwrap();
        $db->execute('DELETE FROM reset_raw')->unwrap();

        try {
            (void) $db->execute('BEGIN');
            (void) $db->execute('INSERT INTO reset_raw (id) VALUES (1)');
            $before = databaseTlsBackend($db, $server);

            $db->reset();

            expect(databaseTlsBackend($db, $server))->toBe($before) // the connection is kept
                ->and($db->fetchAll('SELECT * FROM reset_raw'))->toBe([]); // and the insert is gone
        } finally {
            $db->execute('DROP TABLE reset_raw')->unwrap();
        }
    });

    it('commits a recovered failure that a savepoint undid', function (string $server): void {
        $db = databaseTlsServer($server);
        $db->execute('CREATE TEMPORARY TABLE members (email VARCHAR(50) NOT NULL UNIQUE)')->unwrap();
        $db->execute('INSERT INTO members (email) VALUES (?)', ['dup'])->unwrap();

        $result = $db->transaction(fn(Database $db): Result => $db
            ->execute('INSERT INTO members (email) VALUES (?)', ['first'])
            ->andThen(fn(): Result => $db->execute('SAVEPOINT attempt'))
            ->andThen(fn(): Result => $db->execute('INSERT INTO members (email) VALUES (?)', ['dup']))
            ->catch(ConstraintViolation::class, fn(): Result => $db->execute('ROLLBACK TO SAVEPOINT attempt')));

        expect($result->isOk())->toBeTrue()
            ->and($db->fetchOne('SELECT COUNT(*) AS n FROM members WHERE email = ?', ['first'])->unwrap()->int('n'))
            ->toBe(1);
    })->with('real servers');

    it('reports the last insert id without a sequence name', function (string $server): void {
        $db = databaseTlsServer($server);
        $id = $server === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'SERIAL PRIMARY KEY';
        $db->execute("CREATE TEMPORARY TABLE tickets (id {$id}, title VARCHAR(20) NOT NULL)")->unwrap();
        $db->execute('INSERT INTO tickets (title) VALUES (?)', ['a'])->unwrap();
        $db->execute('INSERT INTO tickets (title) VALUES (?)', ['b'])->unwrap();

        expect($db->lastInsertId())->toBe(2);
    })->with('real servers');

    // What DatabaseInterface::script() promises: MySQL keeps the statements before the failing one, PostgreSQL runs
    // the script as one transaction and keeps none.
    it('runs a script of several statements, and stops at a failing one', function (string $server, array $kept): void {
        $db = databaseTlsServer($server);
        $db->script('CREATE TEMPORARY TABLE a (id INT); CREATE TEMPORARY TABLE b (id INT); INSERT INTO a VALUES (1)');

        expect($db->fetchOne('SELECT count(*) AS n FROM a')->unwrap()->int('n'))->toBe(1)
            ->and(fn() => $db->script('INSERT INTO b VALUES (1); INSERT INTO missing VALUES (1); INSERT INTO b VALUES (2)'))
            ->toThrow(PDOException::class);
        expect(array_map(static fn(Row $row): int => $row->int('id'), $db->fetchAll('SELECT id FROM b ORDER BY id')))
            ->toBe($kept);
    })->with([
        'mysql keeps what ran before' => ['mysql', [1]],
        'postgres rolls the script back' => ['postgres', []],
    ]);

    it('explains a placeholder left without a value, and keeps the healthy connection', function (
        string $server,
        array $params,
    ): void {
        $db = databaseTlsServer($server);
        $backend = databaseTlsBackend($db, $server);

        expect(fn() => $db->fetchAll('SELECT :a AS a, :b AS b', $params))->toThrow(
            InvalidArgumentException::class,
            "The parameters don't match the placeholders",
        );

        expect($db->isConnected)->toBeTrue()
            ->and(databaseTlsBackend($db, $server))->toBe($backend);
    })->with('real servers')->with([
        'named, one missing' => [['a' => 1]],
        'none given' => [[]],
    ]);

    it('reconnects after the server ends the connection', function (string $server): void {
        $db = databaseTlsServer($server);
        $old = databaseTlsBackend($db, $server);
        databaseTlsKill($server, $old);

        try {
            (void) $db->fetchAll('SELECT 1 AS one');
        } catch (PDOException) { // @mago-expect lint:no-empty-catch-clause
            // the statement that finds the connection dead may throw; the next one must not
        }

        expect(databaseTlsBackend($db, $server))->not->toBe($old);
    })->with('real servers');

    it('starts a transaction on a new connection after the server ended the old one', function (string $server): void {
        $db = databaseTlsServer($server);
        $old = databaseTlsBackend($db, $server);
        databaseTlsKill($server, $old);

        $new = $db->transaction(fn(Database $db): mixed => ok(databaseTlsBackend($db, $server)))->unwrap();

        expect($new)->not->toBe($old);
    })->with('real servers');
});
