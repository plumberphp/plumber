<?php

declare(strict_types=1);

namespace Plumber\Database\Exception;

use InvalidArgumentException;

/**
 * A driver setting that can't be used: an environment variable that is missing or unusable, or a constructor
 * argument that would change the DSN. $setting names it (`DB_PORT`, `host`). The message says what to fix and never
 * quotes the value, which may be a secret: a boot that can't go on shows it as it is.
 */
final class InvalidConfiguration extends InvalidArgumentException
{
    private function __construct(
        public readonly string $setting,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** "Set the DB_USERNAME environment variable." */
    public static function missingVariable(string $name): self
    {
        return new self($name, "Set the {$name} environment variable.");
    }

    /** "The DB_PORT environment variable must be a port number, 1 to 65535." */
    public static function invalidVariable(string $name, string $reason): self
    {
        return new self($name, "The {$name} environment variable {$reason}.");
    }

    /**
     * "Set the DB_SSL_CA environment variable to the CA bundle…": fromEnvironment() was pointed at a database off this
     * machine with neither DB_SSL_CA nor DB_SSLMODE set.
     */
    public static function missingTls(): self
    {
        return new self(
            'DB_SSL_CA',
            'Set the DB_SSL_CA environment variable to the CA bundle that signed the database server\'s certificate: '
            . 'without TLS settings, only a database on this machine is allowed. On a network you trust, set '
            . 'DB_SSLMODE=disable instead.',
        );
    }

    /** "host must not contain ";" or NUL bytes." */
    public static function invalidArgument(string $parameter, string $reason): self
    {
        return new self($parameter, "{$parameter} {$reason}.");
    }
}
