<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use PDO;
use PDOException;
use PDOStatement;

/**
 * A sqlite PDO whose prepare/execute/beginTransaction/rollBack can be scripted to fail, to simulate a dropped
 * connection (assign it to Database::$pdo with reflection).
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

    public ?PDOException $bindFailure = null;

    public ?PDOException $rollBackFailure = null;

    public bool $prepareReturnsFalse = false;

    public bool $lastInsertIdReturnsFalse = false;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ScriptedStatement::class, [$this]]);
    }

    /** @param int|string|null $errorCode */
    public static function lost(int $driverCode = 2006, string $sqlState = 'HY000'): PDOException
    {
        $e = new PDOException('MySQL server has gone away');
        $e->errorInfo = [$sqlState, $driverCode, 'MySQL server has gone away'];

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
    public function beginTransaction(): bool
    {
        ++$this->begins;
        if ($this->beginFailures !== []) {
            throw array_shift($this->beginFailures);
        }

        return parent::beginTransaction();
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->rollBackFailure !== null) {
            throw $this->rollBackFailure;
        }

        return parent::rollBack();
    }

    #[\Override]
    public function lastInsertId(?string $name = null): string|false
    {
        $this->lastInsertIdName = $name;

        return $this->lastInsertIdReturnsFalse ? false : parent::lastInsertId($name);
    }
}
