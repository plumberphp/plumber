<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

/**
 * The SQLSTATE codes (and SQLite's native range code) the drivers branch on, named so a comparison reads as what
 * it means rather than as five-character magic.
 *
 * @internal used by the built-in drivers
 */
final class SqlState
{
    /** PDO and MySQL: the bound parameters don't match the statement's placeholders (wrong count). */
    public const string INVALID_PARAMETER_NUMBER = 'HY093';

    /** SQLite reports its native codes under this SQLSTATE class; the real code is in errorInfo[1]. */
    public const string GENERAL_ERROR = 'HY000';

    /** PostgreSQL: a protocol violation, which includes a parameter/placeholder mismatch. */
    public const string PROTOCOL_VIOLATION = '08P01';

    /** SQLite native (errorInfo[1]): a bound value has no matching placeholder (SQLITE_RANGE). */
    public const int SQLITE_RANGE = 25;

    /** PostgreSQL: among others, "cached plan must not change result type", a prepared statement a migration outdated. */
    public const string FEATURE_NOT_SUPPORTED = '0A000';

    /** The class every integrity constraint violation's SQLSTATE starts with: unique, foreign key, not null, check. */
    public const string INTEGRITY_CONSTRAINT_CLASS = '23';

    /** The generic integrity constraint violation: MySQL and MariaDB report every one under it. */
    public const string INTEGRITY_CONSTRAINT_VIOLATION = '23000';

    /** PostgreSQL: an administrator ended the session (pg_terminate_backend). */
    public const string ADMIN_SHUTDOWN = '57P01';

    /** PostgreSQL: another server process crashed, so the server dropped every connection. */
    public const string CRASH_SHUTDOWN = '57P02';

    /** PostgreSQL: the server is starting up or shutting down. */
    public const string CANNOT_CONNECT_NOW = '57P03';

    /** PostgreSQL: idle_session_timeout ended the session. */
    public const string IDLE_SESSION_TIMEOUT = '57P05';

    /** PostgreSQL: idle_in_transaction_session_timeout ended the session. */
    public const string IDLE_IN_TRANSACTION_SESSION_TIMEOUT = '25P03';

    private function __construct() {}
}
