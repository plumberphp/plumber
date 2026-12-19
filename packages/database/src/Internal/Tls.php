<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use Plumber\Database\Exception\InvalidConfiguration;

/**
 * The rule fromEnvironment() keeps for the database transport: without TLS settings, connect only to this machine.
 *
 * @internal used by the built-in drivers
 */
final class Tls
{
    /**
     * Throws when DB_SSLMODE=disable would drop a DB_SSL_CA unseen, or when neither is set for a database off this
     * machine: MySQL would connect in plain text, and libpq with `prefer`, which takes any certificate, or none.
     *
     * @param string $mode DB_SSLMODE, empty when unset
     * @param ?string $ca DB_SSL_CA, null when unset or empty
     */
    public static function check(string $mode, ?string $ca, bool $local): void
    {
        if ($mode === 'disable' && $ca !== null) {
            throw InvalidConfiguration::invalidVariable(
                'DB_SSLMODE',
                'must not be disable next to DB_SSL_CA, which it would ignore',
            );
        }

        if ($mode === '' && $ca === null && !$local) {
            throw InvalidConfiguration::missingTls();
        }
    }

    /**
     * Empty (the client's default), `localhost` in any case, or an address in 127.0.0.0/8 or ::1, however it is
     * spelled. Never a name that only resolves there: a resolver may send it to DNS. `localhost` is pdo_mysql's Unix
     * socket; libpq resolves it, and resolvers answer it with a loopback address (RFC 6761).
     */
    public static function isLocal(string $host): bool
    {
        if ($host === '' || strcasecmp($host, 'localhost') === 0) {
            return true;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP);

        return $ip !== false && (str_starts_with($ip, '127.') || inet_pton($ip) === inet_pton('::1'));
    }

    /**
     * Whether libpq stays on this machine: every host of its comma-separated list is a socket directory (a path from
     * "/") or one isLocal() accepts, so is every address of PGHOSTADDR, and PGSERVICE is unset. libpq reads both from
     * the process environment at each connect, whatever fromEnvironment() was given: a hostaddr is where it connects
     * (the host is then only the name it verifies), and a service file can set one. Not "@name": an abstract socket to
     * libpq 14 and later, a host name to an older one.
     */
    public static function isLocalToLibpq(string $hosts): bool
    {
        return (
            (string) getenv('PGSERVICE', local_only: true) === ''
            && array_all(explode(',', (string) getenv('PGHOSTADDR', local_only: true)), self::isLocal(...))
            && array_all(
                explode(',', $hosts),
                static fn(string $host): bool => str_starts_with($host, '/') || self::isLocal($host),
            )
        );
    }

    private function __construct() {}
}
