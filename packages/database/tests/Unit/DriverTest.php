<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Enum\SslMode;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Exception\InvalidConfiguration;

function databaseDriverPassword(MySql|Postgres $driver): string
{
    return new ReflectionProperty($driver, 'password')->getValue($driver)->getValue();
}

/**
 * Runs $test with $vars in the process environment, where libpq reads them, and restores what was there.
 *
 * @param array<string, string> $vars
 */
function databaseWithProcessEnv(array $vars, Closure $test): void
{
    $previous = array_map(static fn(string $name): string|false => getenv($name, true), array_combine(array_keys($vars), array_keys($vars)));
    foreach ($vars as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        $test();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

/** What a server driver asks for: MySQL's CA bundle (null: no TLS), or PostgreSQL's sslmode (null: libpq's). */
function databaseDriverTls(MySql|Postgres $driver): string|SslMode|null
{
    return $driver instanceof MySql ? $driver->sslCa : $driver->sslMode;
}

function databasePdoError(string $sqlState, ?int $driverCode, string $message = 'failed'): PDOException
{
    $e = new PDOException($message);
    $e->errorInfo = [$sqlState, $driverCode, $message];

    return $e;
}

/** A PDOException with its SQLSTATE as the code only, and no errorInfo: what a wrapper or a proxy throws. */
function databasePdoCodeOnly(string $sqlState): PDOException
{
    $e = new PDOException('code only');
    new ReflectionProperty(Exception::class, 'code')->setValue($e, $sqlState);

    return $e;
}

/** The InvalidConfiguration $build throws: fails the test when it throws nothing. */
function databaseConfigurationError(Closure $build): InvalidConfiguration
{
    try {
        $build();
    } catch (InvalidConfiguration $e) {
        return $e;
    }

    throw new LogicException('Expected an InvalidConfiguration.');
}

/**
 * A sqlite PDO standing in for a server: $answer is what the lock function returns, $calls records its arguments.
 *
 * @param list<list<mixed>> $calls
 */
function databaseFakeLockServer(string $function, int|null $answer, array &$calls): Pdo\Sqlite
{
    $pdo = new Pdo\Sqlite('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->createFunction($function, function (mixed ...$args) use ($answer, &$calls): int|null {
        $calls[] = $args;

        return $answer;
    });

    return $pdo;
}

// A driver whose PDO extension is missing has nothing to test: leave it out rather than fail
dataset('server drivers', fn(): array => array_filter([
    'MySql' => extension_loaded('pdo_mysql') ? [MySql::class, 3_306] : null,
    'Postgres' => extension_loaded('pdo_pgsql') ? [Postgres::class, 5_432] : null,
]));

describe('Database::PDO_DEFAULTS', function (): void {
    // Spelled out, not read back from the constant: Row::int() and bool() rely on native prepares and typed fetches,
    // and only the prepare is retried on a dropped connection because a native prepare is the first round trip.
    it('holds exceptions, associative rows, native prepares and typed fetches', function (): void {
        expect(Database::PDO_DEFAULTS)->toBe([
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    });
});

describe('fromEnvironment()', function (): void {
    $required = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'secret'];

    it('defaults host and port', function (string $driver, int $port) use ($required): void {
        $config = $driver::fromEnvironment($required);
        $matchedRows = $driver === MySql::class ? [Pdo\Mysql::ATTR_FOUND_ROWS => true] : [];

        expect($config->host)->toBe('localhost')
            ->and($config->port)->toBe($port)
            ->and($config->database)->toBe('app')
            ->and($config->username)->toBe('root')
            ->and(databaseDriverPassword($config))->toBe('secret')
            ->and($config->options)->toBe([])
            ->and($config->attributes)->toBe([PDO::ATTR_TIMEOUT => 10] + $matchedRows + Database::PDO_DEFAULTS);
    })->with('server drivers');

    it('allows an empty password', function (string $driver) use ($required): void {
        expect(databaseDriverPassword($driver::fromEnvironment([...$required, 'DB_PASSWORD' => ''])))->toBe('');
    })->with('server drivers');

    it('names a missing required setting', function (string $driver, int $_, string $missing) use ($required): void {
        $env = $required;
        unset($env[$missing]);

        $error = databaseConfigurationError(static fn(): object => $driver::fromEnvironment($env));

        expect($error->setting)->toBe($missing)
            ->and($error->getMessage())->toBe("Set the {$missing} environment variable.");
    })->with('server drivers')->with(['DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);

    it('names a port it cannot use', function (string $driver, int $_, string $port) use ($required): void {
        $error = databaseConfigurationError(static fn(): object => $driver::fromEnvironment([...$required, 'DB_PORT' => $port]));

        expect($error->setting)->toBe('DB_PORT')
            ->and($error->getMessage())->toBe('The DB_PORT environment variable must be a port number, 1 to 65535.');
    })->with('server drivers')->with(['', 'abc', '0', '65536', '3306x']);

    it('reads a valid port', function (string $driver) use ($required): void {
        expect($driver::fromEnvironment([...$required, 'DB_PORT' => '6543'])->port)->toBe(6_543);
    })->with('server drivers');

    it('names a value that would inject a connection parameter, without quoting it', function (
        string $driver,
        int $_,
        string $name,
        string $value,
    ) use ($required): void {
        $error = databaseConfigurationError(static fn(): object => $driver::fromEnvironment([...$required, $name => $value]));

        expect($error->setting)->toBe($name)
            ->and($error->getMessage())->not->toContain('leak');
    })->with('server drivers')->with(['DB_HOST', 'DB_DATABASE'])->with(['x;password=leak', "x\0password=leak"]);

    // Without a TLS setting MySQL sends everything in plain text and libpq's `prefer` accepts any certificate: to a
    // host off this machine that is an attacker's way in, so fromEnvironment() refuses it rather than connect.
    it('refuses a host off this machine without TLS settings, naming DB_SSL_CA', function (
        string $driver,
        int $_,
        string $host,
    ) use ($required): void {
        $error = databaseConfigurationError(static fn(): object => $driver::fromEnvironment([...$required, 'DB_HOST' => $host]));

        expect($error->setting)->toBe('DB_SSL_CA')
            ->and($error->getMessage())->toBe(
                'Set the DB_SSL_CA environment variable to the CA bundle that signed the database server\'s '
                . 'certificate: without TLS settings, only a database on this machine is allowed. On a network you '
                . 'trust, set DB_SSLMODE=disable instead.',
            );
    })->with('server drivers')->with([
        'a name' => 'db.example.net',
        'a compose service' => 'db',
        'a private address' => '10.0.0.5',
        'an IPv6 address' => 'fd00::5',
        'a name under localhost' => 'localhost.example.net',
        'a name that starts like a loopback address' => '127.0.0.1.example.net',
        'localhost with a trailing dot, which a resolver may send to DNS' => 'localhost.',
        'a host list that leaves the machine' => 'localhost,db.example.net',
        'a socket, then a host' => '/var/run/postgresql,db.example.net',
    ]);

    it('verifies the certificate of a host off this machine given DB_SSL_CA', function (string $driver) use (
        $required,
    ): void {
        $config = $driver::fromEnvironment([...$required, 'DB_HOST' => 'db.example.net', 'DB_SSL_CA' => '/ca.pem']);

        expect(databaseDriverTls($config))->toBe($driver === MySql::class ? '/ca.pem' : SslMode::VerifyFull);
    })->with('server drivers');

    it('connects in plain text to a host off this machine only when DB_SSLMODE=disable says so', function (
        string $driver,
    ) use ($required): void {
        $config = $driver::fromEnvironment([...$required, 'DB_HOST' => 'db', 'DB_SSLMODE' => 'disable']);

        expect($config->dsn)->toBe(match ($driver) {
            MySql::class => 'mysql:host=db;port=3306;dbname=app;charset=utf8mb4',
            default => 'pgsql:host=db;port=5432;dbname=app;sslmode=disable',
        })->and(databaseDriverTls($config))->toBe($driver === MySql::class ? null : SslMode::Disable);
    })->with('server drivers');

    // A compose file's DB_SSLMODE=disable, overridden with a DB_SSL_CA for production, would drop the bundle unseen
    it('refuses DB_SSLMODE=disable next to DB_SSL_CA, which it would ignore', function (string $driver) use (
        $required,
    ): void {
        $error = databaseConfigurationError(static fn(): object => $driver::fromEnvironment([
            ...$required,
            'DB_HOST' => 'db.example.net',
            'DB_SSLMODE' => 'disable',
            'DB_SSL_CA' => '/ca.pem',
        ]));

        expect($error->setting)->toBe('DB_SSLMODE')
            ->and($error->getMessage())
            ->toBe('The DB_SSLMODE environment variable must not be disable next to DB_SSL_CA, which it would ignore.');
    })->with('server drivers');

    it('connects to a loopback address without TLS settings', function (string $driver, int $_, string $host) use (
        $required,
    ): void {
        $config = $driver::fromEnvironment([...$required, 'DB_HOST' => $host]);

        expect($config->host)->toBe($host)
            ->and(databaseDriverTls($config))->toBeNull();
    })->with('server drivers')->with([
        'localhost',
        'LocalHost',
        '127.0.0.1',
        '127.0.0.53',
        '::1',
        '0:0:0:0:0:0:0:1',
        'empty: the client\'s default, this machine' => '',
    ]);

    it('reads getenv() when no environment is given', function (string $driver) use ($required): void {
        $previous = getenv();
        foreach ($required as $name => $value) {
            putenv("{$name}={$value}");
        }

        try {
            expect($driver::fromEnvironment()->username)->toBe('root');
        } finally {
            foreach (array_keys($required) as $name) {
                isset($previous[$name]) ? putenv("{$name}={$previous[$name]}") : putenv($name);
            }
        }
    })->with('server drivers');
});

describe('server drivers', function (): void {
    it('never shows the password when dumped or serialized', function (string $driver): void {
        $config = new $driver('app', 'root', 'hunter2');

        expect(print_r($config, true))->not->toContain('hunter2')
            ->and(var_export($config, true))->not->toContain('hunter2')
            ->and(json_encode($config))->not->toContain('hunter2')
            ->and(fn() => serialize($config))->toThrow(Exception::class);
    })->with('server drivers');

    it('keeps the connect timeout under options of your own, which win', function (string $driver): void {
        $config = new $driver('app', 'root', '', options: [PDO::ATTR_PERSISTENT => false]);
        $timeout = new $driver('app', 'root', '', options: [PDO::ATTR_TIMEOUT => 3]);

        expect($config->attributes[PDO::ATTR_TIMEOUT])->toBe(10)
            ->and($config->attributes[PDO::ATTR_PERSISTENT])->toBeFalse()
            ->and($timeout->attributes[PDO::ATTR_TIMEOUT])->toBe(3);
    })->with('server drivers');

    // What reaches PDO (user, password, attributes) is checked against real servers: tests/Tls, not part of check.
    it('throws a PDOException when the server can\'t be reached', function (string $driver): void {
        expect(fn() => new $driver('app', 'root', '', host: '127.0.0.1', port: 1)->connect())
            ->toThrow(PDOException::class);
    })->with('server drivers');

    it('never puts the password in the exception of a failed connection, even with arguments in traces', function (
        string $driver,
    ): void {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new $driver('app', 'root', 'hunter2', host: '127.0.0.1', port: 1)->connect();
            $failure = null;
        } catch (PDOException $e) {
            $failure = $e;
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }

        expect($failure)->toBeInstanceOf(PDOException::class)
            ->and((string) $failure)->not->toContain('hunter2');
    })->with('server drivers');
});

describe('MySql', function (): void {
    beforeEach(fn() => extension_loaded('pdo_mysql') || $this->markTestSkipped('pdo_mysql is not loaded'));

    it('verifies the server certificate over TLS when given a CA bundle', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SSL_CA' => '/etc/ssl/ca.pem'];
        $tls = MySql::fromEnvironment($env);

        expect($tls->sslCa)->toBe('/etc/ssl/ca.pem')
            ->and($tls->attributes[Pdo\Mysql::ATTR_SSL_CA])->toBe('/etc/ssl/ca.pem')
            ->and($tls->attributes[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBeTrue()
            ->and(MySql::fromEnvironment([...$env, 'DB_SSL_CA' => ''])->sslCa)->toBeNull()
            ->and(new MySql('app', 'root', '')->attributes)->not->toHaveKey(Pdo\Mysql::ATTR_SSL_CA);
    });

    it('reads DB_SSLMODE: verify needs DB_SSL_CA, disable turns TLS off', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_HOST' => 'db.example.net'];
        $verify = MySql::fromEnvironment([...$env, 'DB_SSLMODE' => 'verify', 'DB_SSL_CA' => '/ca.pem']);
        $noCa = databaseConfigurationError(static fn(): object => MySql::fromEnvironment([...$env, 'DB_SSLMODE' => 'verify']));

        expect($verify->sslCa)->toBe('/ca.pem')
            ->and($verify->attributes[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBeTrue()
            ->and(MySql::fromEnvironment([...$env, 'DB_SSLMODE' => 'disable'])->sslCa)->toBeNull()
            ->and($noCa->setting)->toBe('DB_SSL_CA')
            ->and($noCa->getMessage())->toBe('Set the DB_SSL_CA environment variable.');
    });

    it('names a DB_SSLMODE it does not know, never its value', function (string $mode): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_SSL_CA' => '/ca.pem'];
        $error = databaseConfigurationError(static fn(): object => MySql::fromEnvironment([...$env, 'DB_SSLMODE' => $mode]));

        expect($error->setting)->toBe('DB_SSLMODE')
            ->and($error->getMessage())->toBe('The DB_SSLMODE environment variable must be one of disable, verify.');
    })->with(['verify-full', 'require', 'DISABLE', 'on']);

    it('puts options of your own over the TLS settings', function (): void {
        $mine = [Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false, Pdo\Mysql::ATTR_SSL_CA => '/other.pem'];
        $driver = new MySql('app', 'root', '', sslCa: '/ca.pem', options: $mine);

        expect($driver->attributes[Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBeFalse()
            ->and($driver->attributes[Pdo\Mysql::ATTR_SSL_CA])->toBe('/other.pem');
    });

    it('counts the rows an UPDATE matched, as PostgreSQL and SQLite do, unless options say otherwise', function (): void {
        $changed = new MySql('app', 'root', '', options: [Pdo\Mysql::ATTR_FOUND_ROWS => false]);

        expect(new MySql('app', 'root', '')->attributes[Pdo\Mysql::ATTR_FOUND_ROWS])->toBeTrue()
            ->and($changed->attributes[Pdo\Mysql::ATTR_FOUND_ROWS])->toBeFalse();
    });

    it('builds the DSN', function (): void {
        $env = [
            'DB_DATABASE' => 'app',
            'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '',
            'DB_HOST' => 'db.internal',
            'DB_PORT' => '3307',
            'DB_CHARSET' => 'latin1',
            'DB_SSLMODE' => 'disable',
        ];

        expect(MySql::fromEnvironment($env)->dsn)->toBe('mysql:host=db.internal;port=3307;dbname=app;charset=latin1')
            ->and(new MySql('app', 'root', '')->dsn)->toBe('mysql:host=localhost;port=3306;dbname=app;charset=utf8mb4');
    });

    // pdo_mysql reads the DSN as a C string: what follows a NUL (the charset, say) is silently dropped
    it('rejects a semicolon that would inject a DSN parameter, and a NUL byte that would cut the DSN', function (
        string $name,
        string $value,
    ): void {
        $error = databaseConfigurationError(
            static fn(): object => new MySql(...['database' => 'app', 'username' => 'u', 'password' => 'p', $name => $value]),
        );

        expect($error)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($error->setting)->toBe($name)
            ->and($error->getMessage())->toBe("{$name} must not contain \";\" or NUL bytes.");
    })->with(['host', 'database', 'charset'])->with(['x;y=z', "x\0y"]);

    it('reports an unsafe DB_CHARSET', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_CHARSET' => 'utf8;x=y'];

        expect(databaseConfigurationError(static fn(): object => MySql::fromEnvironment($env))->setting)->toBe('DB_CHARSET');
    });

    it('tells a lost connection from a failed statement', function (PDOException $e, bool $lost): void {
        expect(new MySql('app', 'root', '')->isConnectionLost($e))->toBe($lost);
    })->with([
        'gone away (2006)' => [databasePdoError('HY000', 2_006), true],
        'lost during query (2013)' => [databasePdoError('HY000', 2_013), true],
        'MariaDB connection killed (1927)' => [databasePdoError('HY000', 1_927), true],
        'lost connection, extended (2055)' => [databasePdoError('HY000', 2_055), true],
        'MariaDB idle disconnect (4031)' => [databasePdoError('HY000', 4_031), true],
        'SQLSTATE class 08' => [databasePdoError('08S01', 2_002), true],
        'syntax error' => [databasePdoError('42000', 1_064), false],
        'duplicate key' => [databasePdoError('23000', 1_062), false],
        'lock wait timeout' => [databasePdoError('HY000', 1_205), false],
        'deadlock' => [databasePdoError('40001', 1_213), false],
        'no errorInfo' => [new PDOException('plain'), false],
        'SQLSTATE class 08 as the code only' => [databasePdoCodeOnly('08006'), true],
    ]);
});

describe('Postgres', function (): void {
    beforeEach(fn() => extension_loaded('pdo_pgsql') || $this->markTestSkipped('pdo_pgsql is not loaded'));

    it('builds the DSN', function (): void {
        expect(new Postgres('app', 'u', 'p', host: 'db.internal', port: 6_543)->dsn)
            ->toBe('pgsql:host=db.internal;port=6543;dbname=app')
            ->and(new Postgres('app', 'u', 'p', sslMode: SslMode::VerifyFull, sslRootCert: '/etc/ssl/ca.pem')->dsn)
            ->toBe('pgsql:host=localhost;port=5432;dbname=app;sslmode=verify-full;sslrootcert=/etc/ssl/ca.pem');
    });

    it('reads DB_SSLMODE and DB_SSL_CA, leaving them to libpq when unset or empty', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => ''];
        $tls = Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => 'verify-full', 'DB_SSL_CA' => '/ca.pem']);
        $empty = Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => '', 'DB_SSL_CA' => '']);

        expect($tls->sslMode)->toBe(SslMode::VerifyFull)
            ->and($tls->sslRootCert)->toBe('/ca.pem')
            ->and($empty->sslMode)->toBeNull()
            ->and($empty->sslRootCert)->toBeNull()
            ->and($empty->dsn)->toBe('pgsql:host=localhost;port=5432;dbname=app');
    });

    // libpq reads sslrootcert only for verify-ca and verify-full: without a mode it would fall back to `prefer`,
    // which encrypts when it can and verifies nothing, while MySql verifies as soon as it has a CA.
    it('verifies the server certificate when given a CA bundle and no mode', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_SSL_CA' => '/ca.pem'];
        $fromEnvironment = Postgres::fromEnvironment($env);
        $constructed = new Postgres('app', 'u', '', sslRootCert: '/ca.pem');

        expect($fromEnvironment->sslMode)->toBe(SslMode::VerifyFull)
            ->and($fromEnvironment->dsn)->toBe('pgsql:host=localhost;port=5432;dbname=app;sslmode=verify-full;sslrootcert=/ca.pem')
            ->and($constructed->sslMode)->toBe(SslMode::VerifyFull)
            ->and($constructed->dsn)->toBe($fromEnvironment->dsn);
    });

    it('keeps a mode of your own next to a CA bundle', function (SslMode $mode): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_SSL_CA' => '/ca.pem'];

        expect(Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => $mode->value])->sslMode)->toBe($mode)
            ->and(new Postgres('app', 'u', '', sslMode: $mode, sslRootCert: '/ca.pem')->sslMode)->toBe($mode);
    })->with(array_values(array_filter(SslMode::cases(), static fn(SslMode $mode): bool => $mode !== SslMode::Disable)));

    it('keeps disable next to a CA bundle given to the constructor, which checks nothing', function (): void {
        expect(new Postgres('app', 'u', '', sslMode: SslMode::Disable, sslRootCert: '/ca.pem')->dsn)
            ->toBe('pgsql:host=localhost;port=5432;dbname=app;sslmode=disable;sslrootcert=/ca.pem');
    });

    // libpq reads these from the process environment, whatever $env holds: a hostaddr is where it connects (DB_HOST
    // is then only the name it verifies), and a service file can set one
    it('counts a PGHOSTADDR off this machine, or any PGSERVICE, as a database off this machine', function (
        string $name,
        string $value,
    ): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_HOST' => '127.0.0.1'];

        databaseWithProcessEnv([$name => $value], static function () use ($env): void {
            $error = databaseConfigurationError(static fn(): object => Postgres::fromEnvironment($env));

            expect($error->setting)->toBe('DB_SSL_CA')
                ->and(Postgres::fromEnvironment([...$env, 'DB_SSL_CA' => '/ca.pem'])->sslMode)->toBe(SslMode::VerifyFull)
                ->and(Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => 'disable'])->sslMode)->toBe(SslMode::Disable);
        });
    })->with([
        'a hostaddr off this machine' => ['PGHOSTADDR', '10.0.0.5'],
        'a hostaddr list that leaves it' => ['PGHOSTADDR', '127.0.0.1,10.0.0.5'],
        'a service, which can set a hostaddr' => ['PGSERVICE', 'app'],
    ]);

    it('takes only DB_SSLMODE or DB_SSL_CA as TLS settings, not libpq\'s own PGSSLMODE', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_HOST' => 'db.example.net'];

        databaseWithProcessEnv(['PGSSLMODE' => 'verify-full'], static function () use ($env): void {
            expect(databaseConfigurationError(static fn(): object => Postgres::fromEnvironment($env))->setting)
                ->toBe('DB_SSL_CA');
        });
    });

    it('connects without TLS settings when PGHOSTADDR stays on this machine', function (string $address): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_HOST' => 'localhost'];

        databaseWithProcessEnv(['PGHOSTADDR' => $address, 'PGSERVICE' => ''], static function () use ($env): void {
            expect(Postgres::fromEnvironment($env)->sslMode)->toBeNull();
        });
    })->with(['127.0.0.1', '::1', 'empty' => '']);

    it('keeps a DB_SSLMODE of your own for a host off this machine, even one that verifies nothing', function (
        SslMode $mode,
    ): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_HOST' => 'db.example.net'];

        expect(Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => $mode->value])->sslMode)->toBe($mode);
    })->with(SslMode::cases());

    // libpq reads a host that starts with "/" as a socket directory, and tries a comma-separated list in order
    it('connects to a socket directory, or a list of local hosts, without TLS settings', function (string $host): void {
        $config = Postgres::fromEnvironment(['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => '', 'DB_HOST' => $host]);

        expect($config->sslMode)->toBeNull()
            ->and($config->dsn)->toBe("pgsql:host={$host};port=5432;dbname=app");
    })->with(['/var/run/postgresql', '/tmp,localhost', 'localhost,127.0.0.1,::1']);

    it('names a DB_SSLMODE libpq does not know, and an unsafe DB_SSL_CA', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => ''];
        $mode = databaseConfigurationError(static fn(): object => Postgres::fromEnvironment([...$env, 'DB_SSLMODE' => 'on']));
        $ca = databaseConfigurationError(
            static fn(): object => Postgres::fromEnvironment([...$env, 'DB_SSL_CA' => '/ca.pem sslmode=disable']),
        );

        expect($mode->setting)->toBe('DB_SSLMODE')
            ->and($mode->getMessage())
            ->toBe('The DB_SSLMODE environment variable must be one of disable, allow, prefer, require, verify-ca, verify-full.')
            ->and($ca->setting)->toBe('DB_SSL_CA');
    });

    it('rejects characters that would inject a connection parameter', function (string $name, string $value): void {
        expect(fn() => new Postgres(...['database' => 'app', 'username' => 'u', 'password' => 'p', $name => $value]))
            ->toThrow(InvalidConfiguration::class, "{$name} must not contain");
    })->with(['host', 'database', 'sslRootCert'])->with([
        'x;sslmode=disable',
        'x sslmode=disable',
        "x'",
        'x\\',
        "x\0y", // libpq stops reading the DSN at a NUL: sslmode and sslrootcert after it would be dropped
    ]);

    // errorInfo as pdo_pgsql reports it, captured against PostgreSQL 17
    it('tells a lost connection from a failed statement', function (PDOException $e, bool $lost): void {
        expect(new Postgres('app', 'u', 'p')->isConnectionLost($e))->toBe($lost);
    })->with([
        'server closed the connection' => [databasePdoError('HY000', 7, 'server closed the connection unexpectedly'), true],
        'no connection to the server' => [databasePdoError('HY000', 7, 'no connection to the server'), true],
        'admin shutdown' => [databasePdoError('57P01', 7), true],
        'crash shutdown' => [databasePdoError('57P02', 7), true],
        'cannot connect now' => [databasePdoError('57P03', 7), true],
        'idle session timeout' => [databasePdoError('57P05', 7), true],
        'idle in transaction session timeout' => [databasePdoError('25P03', 7), true],
        'SQLSTATE class 08' => [databasePdoError('08006', 7), true],
        'syntax error' => [databasePdoError('42601', 7), false],
        'unique violation' => [databasePdoError('23505', 7), false],
        'statement timeout' => [databasePdoError('57014', 7), false],
        'deadlock' => [databasePdoError('40P01', 7), false],
        'other HY000' => [databasePdoError('HY000', 1), false],
        'no errorInfo' => [new PDOException('plain'), false],
        'SQLSTATE class 08 as the code only' => [databasePdoCodeOnly('08006'), true],
    ]);
});

describe('Postgres reset', function (): void {
    it('resets the session in one round trip, and leaves the prepared statements alone', function (): void {
        $pdo = new class('sqlite::memory:') extends PDO {
            /** @var list<string> */
            public array $executed = [];

            #[\Override]
            public function exec(string $statement): int|false
            {
                $this->executed[] = $statement;

                return 0;
            }
        };

        new Postgres('app', 'app', 'secret')->reset($pdo);

        expect($pdo->executed)->toHaveCount(1)
            ->and($pdo->executed[0])->toContain('RESET SESSION AUTHORIZATION', 'RESET ALL', 'pg_advisory_unlock_all()')
            ->toContain('UNLISTEN *', 'CLOSE ALL')
            ->not->toContain('DISCARD', 'DEALLOCATE');
    });
});

describe('Sqlite', function (): void {
    it('connects in memory with the defaults and enforces foreign keys', function (): void {
        $pdo = new Sqlite()->connect();

        expect($pdo->query('PRAGMA foreign_keys')->fetchColumn())->toBe(1)
            ->and($pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES))->toBeFalse();
    });

    it('reports a broken reference as a constraint violation', function (): void {
        $db = new Database(new Sqlite());
        $db->execute('CREATE TABLE a (id INTEGER PRIMARY KEY)')->unwrap();
        $db->execute('CREATE TABLE b (a_id INTEGER REFERENCES a (id))')->unwrap();

        expect($db->execute('INSERT INTO b (a_id) VALUES (1)')->unwrapErr())->toBeInstanceOf(ConstraintViolation::class);
    });

    it('opens a file', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'plumber');

        try {
            new Sqlite($path)->connect()->exec('CREATE TABLE t (id INTEGER)');

            expect(new Sqlite($path)->connect()->query('SELECT count(*) FROM t')->fetchColumn())->toBe(0);
        } finally {
            unlink($path);
        }
    });

    it('reads DB_PATH, and requires it: a missing one would fall back to a database lost on restart', function (): void {
        expect(Sqlite::fromEnvironment(['DB_PATH' => '/var/lib/app.sqlite'])->path)->toBe('/var/lib/app.sqlite')
            ->and(Sqlite::fromEnvironment(['DB_PATH' => ':memory:'])->path)->toBe(':memory:')
            ->and(databaseConfigurationError(static fn(): object => Sqlite::fromEnvironment([]))->getMessage())
            ->toBe('Set the DB_PATH environment variable.')
            ->and(databaseConfigurationError(static fn(): object => Sqlite::fromEnvironment(['DB_PATH' => '']))->setting)
            ->toBe('DB_PATH');
    });

    it('never reports a lost connection', function (): void {
        expect(new Sqlite()->isConnectionLost(databasePdoError('08006', 7)))->toBeFalse();
    });
});

describe('advisory locks', function (): void {
    it('MySql scopes GET_LOCK names to the database and reads its answer', function (?int $answer, bool $taken): void {
        $calls = [];
        $pdo = databaseFakeLockServer('GET_LOCK', $answer, $calls);

        expect(new MySql('app', 'root', '')->tryLock($pdo, 'job'))->toBe($taken)
            ->and($calls)->toBe([['app:job', 0]]);
    })->with([
        'taken' => [1, true],
        'held elsewhere' => [0, false],
        'error' => [null, false],
    ]);

    it('MySql hashes names over the 64 character limit', function (): void {
        $calls = [];
        $pdo = databaseFakeLockServer('GET_LOCK', 1, $calls);
        $name = str_repeat('x', 61);

        new MySql('app', 'root', '')->tryLock($pdo, $name);

        expect($calls[0][0])->toBe(sha1("app:{$name}"));
    });

    it('MySql keeps names that fit the 64 character limit as they are', function (): void {
        $calls = [];
        $pdo = databaseFakeLockServer('GET_LOCK', 1, $calls);
        $name = str_repeat('x', 60);

        new MySql('app', 'root', '')->tryLock($pdo, $name);

        expect($calls[0][0])->toBe("app:{$name}");
    });

    it('MySql releases with RELEASE_LOCK', function (): void {
        $calls = [];
        $pdo = databaseFakeLockServer('RELEASE_LOCK', 1, $calls);

        new MySql('app', 'root', '')->unlock($pdo, 'job');

        expect($calls)->toBe([['app:job']]);
    });

    it('Postgres takes and releases a hashed advisory lock', function (int $answer, bool $taken): void {
        $hashed = [];
        $locked = [];
        $unlocked = [];
        $pdo = databaseFakeLockServer('hashtextextended', 42, $hashed);
        $pdo->createFunction('pg_try_advisory_lock', function (int $key) use ($answer, &$locked): int {
            $locked[] = $key;

            return $answer;
        });
        $pdo->createFunction('pg_advisory_unlock', function (int $key) use (&$unlocked): int {
            $unlocked[] = $key;

            return 1;
        });
        $driver = new Postgres('app', 'root', '');

        expect($driver->tryLock($pdo, 'job'))->toBe($taken);
        $driver->unlock($pdo, 'job');

        expect($hashed)->toBe([['job', 0], ['job', 0]])
            ->and($locked)->toBe([42])
            ->and($unlocked)->toBe([42]);
    })->with([
        'taken' => [1, true],
        'held elsewhere' => [0, false],
    ]);

    it('Sqlite locks per name and database across connections', function (): void {
        $driver = new Sqlite();
        $name = uniqid('job-', true);
        $first = $driver->connect();
        $second = $driver->connect();

        expect($driver->tryLock($first, $name))->toBeTrue()
            ->and($driver->tryLock($second, $name))->toBeFalse()
            ->and($driver->tryLock($second, "{$name}-other"))->toBeTrue()
            ->and(new Sqlite(sys_get_temp_dir() . '/other.db')->tryLock($second, $name))->toBeTrue();

        $driver->unlock($first, $name);

        expect($driver->tryLock($second, $name))->toBeTrue();
    });

    it('Sqlite keys the lock by the file, however its path is spelled', function (): void {
        $dir = sys_get_temp_dir() . '/' . uniqid('plumber-lock-', true);
        mkdir("{$dir}/sub", recursive: true);
        touch("{$dir}/app.db");
        $name = uniqid('job-', true);

        try {
            $held = new Sqlite("{$dir}/app.db");
            $spellings = [new Sqlite("{$dir}/./app.db"), new Sqlite("{$dir}/sub/../app.db")];
            $pdo = $held->connect(); // the lock ends with its connection

            expect($held->tryLock($pdo, $name))->toBeTrue();
            foreach ($spellings as $driver) {
                expect($driver->tryLock($driver->connect(), $name))->toBeFalse();
            }
        } finally {
            unlink("{$dir}/app.db");
            rmdir("{$dir}/sub");
            rmdir($dir);
        }
    });

    it('Sqlite refuses to lock when it can\'t open the lock file', function (): void {
        $driver = new Sqlite();
        $name = uniqid('job-', true);
        $dir = sys_get_temp_dir() . '/plumber-sqlite-locks-' . (function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid());
        if (!is_dir($dir)) {
            mkdir($dir, 0700);
        }

        $path = "{$dir}/" . sha1(":memory:\0{$name}") . '.lock';
        mkdir($path); // a directory can't be opened for writing
        set_error_handler(static fn(): bool => true); // fopen() warns before the driver throws

        try {
            expect(fn() => $driver->tryLock($driver->connect(), $name))
                ->toThrow(RuntimeException::class, "Can't open the lock file {$path}.");
        } finally {
            restore_error_handler();
            rmdir($path);
        }
    });

    it('Sqlite releases the locks of a dropped connection', function (): void {
        $driver = new Sqlite();
        $name = uniqid('job-', true);
        $pdo = $driver->connect();
        $driver->tryLock($pdo, $name);

        $pdo = null;

        expect($driver->tryLock($driver->connect(), $name))->toBeTrue();
    });

    it('Sqlite ignores an unlock of a lock it does not hold', function (): void {
        $driver = new Sqlite();

        expect(fn() => $driver->unlock($driver->connect(), 'never-taken'))->not->toThrow(Throwable::class);
    });

    it('Sqlite ignores a second unlock of the same lock, and can take it again', function (): void {
        $driver = new Sqlite();
        $name = uniqid('job-', true);
        $pdo = $driver->connect();
        expect($driver->tryLock($pdo, $name))->toBeTrue();

        $driver->unlock($pdo, $name);

        // the closed file must not stay behind, or fclose() would be called on it again
        expect(fn() => $driver->unlock($pdo, $name))->not->toThrow(Throwable::class)
            ->and($driver->tryLock($pdo, $name))->toBeTrue();
    });
});
