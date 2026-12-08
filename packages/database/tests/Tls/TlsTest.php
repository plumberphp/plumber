<?php

declare(strict_types=1);

use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Enum\SslMode;

/*
 * Against the TLS-only servers of ./compose.yaml, with the certificates of ./certs.sh. Run them with ./run.sh
 * (see README.md); without PLUMBER_DATABASE_TLS=1 they are skipped, so `composer test` never needs the servers.
 */

function databaseTlsCert(string $name): string
{
    return __DIR__ . "/certs/{$name}.crt";
}

function databaseTlsMySql(?string $ca, string $host = '127.0.0.1', array $options = []): Database
{
    return new Database(new MySql('app', 'app', 'secret', host: $host, port: 13306, options: $options, sslCa: $ca));
}

function databaseTlsPostgres(?SslMode $mode, ?string $ca, string $host = 'localhost'): Database
{
    return new Database(new Postgres('app', 'app', 'secret', host: $host, port: 15432, sslMode: $mode, sslRootCert: $ca));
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

        foreach ([databaseTlsMySql(databaseTlsCert('ca')), new Database(MySql::fromEnvironment($env)->unwrap())] as $db) {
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
            new Database(Postgres::fromEnvironment($env)->unwrap()),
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
