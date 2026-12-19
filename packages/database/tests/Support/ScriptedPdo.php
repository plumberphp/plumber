<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * A sqlite PDO whose prepare/execute/beginTransaction/commit/rollBack can be scripted to fail, to simulate a dropped
 * connection (assign it to Database::$pdo with reflection), or a server that aborts a transaction on a failed
 * statement.
 */
final class ScriptedPdo extends PDO
{
    public int $prepares = 0;

    public int $executes = 0;

    public int $begins = 0;

    /** closeCursor() calls of the statements this connection made */
    public int $closes = 0;

    /** What lastInsertId() was last asked for */
    public ?string $lastInsertIdName = null;

    /** @var list<PDOException> consumed one per prepare() */
    public array $prepareFailures = [];

    /** @var list<PDOException> consumed one per begin */
    public array $beginFailures = [];

    public ?PDOException $executeFailure = null;

    /** Thrown by the next execute() only */
    public ?PDOException $nextExecuteFailure = null;

    /** Thrown by the next fetch() or fetchAll() only */
    public ?PDOException $nextFetchFailure = null;

    /** Thrown by lastInsertId(), like currval() before any nextval() */
    public ?PDOException $lastInsertIdFailure = null;

    /** Thrown by every closeCursor() */
    public ?PDOException $closeFailure = null;

    public ?PDOException $bindFailure = null;

    public ?PDOException $commitFailure = null;

    public ?PDOException $rollBackFailure = null;

    /** pdo_pgsql's inTransaction() is true on a dead connection, whether or not a transaction was begun. */
    public bool $reportsTransactionWhenDead = false;

    /** query() calls: Database runs everything else through prepare(), so these are its probes */
    public int $queries = 0;

    /**
     * PostgreSQL's way: a failed statement aborts the open transaction. Every statement after it fails with SQLSTATE
     * 25P02, and COMMIT rolls back without an error. MySQL and SQLite only undo the failed statement.
     */
    public bool $abortsTransactionOnFailure = false;

    public bool $prepareReturnsFalse = false;

    public bool $lastInsertIdReturnsFalse = false;

    /** exec() calls: only script() sends one */
    public int $execs = 0;

    /** Thrown by every exec(), after it is counted */
    public ?PDOException $execFailure = null;

    private bool $aborted = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ScriptedStatement::class, [$this]]);
    }

    /** @param int|string|null $errorCode */
    public static function lost(int $driverCode = 2_006, string $sqlState = 'HY000'): PDOException
    {
        $e = new PDOException('MySQL server has gone away');
        $e->errorInfo = [$sqlState, $driverCode, 'MySQL server has gone away'];

        return $e;
    }

    /** What pdo_pgsql throws from execute() when a migration changed the columns a prepared statement returns. */
    public static function cachedPlanChanged(): PDOException
    {
        $detail = 'ERROR:  cached plan must not change result type';
        $e = new PDOException("SQLSTATE[0A000]: Feature not supported: 7 {$detail}");
        $e->errorInfo = ['0A000', 7, $detail];
        new \ReflectionProperty(\Exception::class, 'code')->setValue($e, '0A000');

        return $e;
    }

    /** What pdo_pgsql throws from a statement sent inside an aborted transaction. */
    public static function aborted(): PDOException
    {
        $detail = 'ERROR:  current transaction is aborted, commands ignored until end of transaction block';
        $e = new PDOException("SQLSTATE[25P02]: In failed sql transaction: 7 {$detail}");
        $e->errorInfo = ['25P02', 7, $detail];
        new \ReflectionProperty(\Exception::class, 'code')->setValue($e, '25P02');

        return $e;
    }

    /** What pdo_mysql and pdo_pgsql throw from execute() when placeholders and values don't match (SQLite never does). */
    public static function invalidParameterNumber(): PDOException
    {
        $e = new PDOException('SQLSTATE[HY093]: Invalid parameter number: number of bound variables does not match number of tokens');
        $e->errorInfo = ['HY093', null, null];
        new \ReflectionProperty(\Exception::class, 'code')->setValue($e, 'HY093');

        return $e;
    }

    /**
     * What pdo_pgsql throws from execute() when the statement has more placeholders than the values sent, the
     * default $detail (PostgreSQL's SQLSTATE 08P01 is a general protocol violation).
     */
    public static function protocolViolation(
        string $detail = 'bind message supplies 1 parameters, but prepared statement "pdo_stmt_00000001" requires 2',
    ): PDOException {
        $e = new PDOException("SQLSTATE[08P01]: <<Unknown error>>: 7 ERROR:  {$detail}");
        $e->errorInfo = ['08P01', 7, "ERROR:  {$detail}"];
        new \ReflectionProperty(\Exception::class, 'code')->setValue($e, '08P01');

        return $e;
    }

    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->prepares;
        if ($this->prepareFailures !== []) {
            throw array_shift($this->prepareFailures);
        }

        return $this->prepareReturnsFalse ? false : parent::prepare($query, $options);
    }

    #[\Override]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        ++$this->queries;
        $this->refuseWhenAborted();

        return parent::query(...func_get_args());
    }

    /** @throws PDOException inside a transaction a failed statement aborted */
    public function refuseWhenAborted(): void
    {
        if ($this->aborted) {
            throw self::aborted();
        }
    }

    /** Called by a statement that failed. */
    public function statementFailed(): void
    {
        $this->aborted = $this->abortsTransactionOnFailure && parent::inTransaction();
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        ++$this->begins;
        if ($this->beginFailures !== []) {
            throw array_shift($this->beginFailures);
        }

        return parent::beginTransaction();
    }

    #[\Override]
    public function commit(): bool
    {
        if ($this->commitFailure !== null) {
            throw $this->commitFailure;
        }

        if ($this->aborted) {
            // what PostgreSQL does: no error, and the transaction is gone with its changes
            $this->aborted = false;

            return parent::rollBack();
        }

        return parent::commit();
    }

    #[\Override]
    public function inTransaction(): bool
    {
        return $this->reportsTransactionWhenDead || parent::inTransaction();
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->rollBackFailure !== null) {
            throw $this->rollBackFailure;
        }

        $this->aborted = false;

        return parent::rollBack();
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        ++$this->execs;
        if ($this->execFailure !== null) {
            throw $this->execFailure;
        }

        return parent::exec($statement);
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string|false
    {
        $this->lastInsertIdName = $name;
        if ($this->lastInsertIdFailure !== null) {
            $this->statementFailed();

            throw $this->lastInsertIdFailure;
        }

        return $this->lastInsertIdReturnsFalse ? false : parent::lastInsertId($name);
    }
}
