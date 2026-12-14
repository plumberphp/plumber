<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use Override;
use PDO;
use PDOException;
use Plumber\Database\Contract\ResettableDriverInterface;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Sqlite;

/**
 * An in-memory sqlite whose tryLock() answers and connect() failures are scripted, and whose connects, tryLock() calls
 * and unlock() calls are recorded: to replay a lock that is busy for a while, a connection that dies as the lock is
 * taken, or a server that is down for a few attempts. Tells lost connections apart like MySql, so
 * ScriptedPdo::lost() is one.
 */
final class ScriptedDriver implements ResettableDriverInterface
{
    public int $connects = 0;

    public int $tryLocks = 0;

    /** @var list<PDOException> consumed one per connect(): the server is down for that many attempts */
    public array $connectFailures = [];

    /** @var list<PDO> the connection of each unlock() */
    public array $unlocked = [];

    /** @var array<string, PDOException> unlock() of these names records the call, then throws */
    public array $unlockFailures = [];

    /** @var list<PDO> the connection of each reset() */
    public array $resets = [];

    /** Thrown by reset(), after it records the call */
    public ?\Throwable $resetFailure = null;

    /** @var list<bool|PDOException> consumed one per tryLock(): an empty list grants the lock */
    public array $answers = [];

    #[Override]
    public function connect(): PDO
    {
        ++$this->connects;
        if ($this->connectFailures !== []) {
            throw array_shift($this->connectFailures);
        }

        return new Sqlite()->connect();
    }

    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        return new MySql('app', 'root', '')->isConnectionLost($e);
    }

    #[Override]
    public function isParameterMismatch(PDOException $e): bool
    {
        return new Sqlite()->isParameterMismatch($e);
    }

    #[Override]
    public function tryLock(PDO $pdo, string $name): bool
    {
        ++$this->tryLocks;
        $answer = array_shift($this->answers) ?? true;

        if ($answer instanceof PDOException) {
            $pdo instanceof ScriptedPdo && $pdo->statementFailed();

            throw $answer;
        }

        return $answer;
    }

    #[Override]
    public function unlock(PDO $pdo, string $name): void
    {
        $this->unlocked[] = $pdo;
        if (array_key_exists($name, $this->unlockFailures)) {
            $pdo instanceof ScriptedPdo && $pdo->statementFailed();

            throw $this->unlockFailures[$name];
        }
    }

    #[Override]
    public function reset(PDO $pdo): void
    {
        $this->resets[] = $pdo;
        if ($this->resetFailure !== null) {
            throw $this->resetFailure;
        }
    }
}
