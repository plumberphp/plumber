<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use Override;
use PDO;
use PDOException;
use Plumber\Database\Contract\DriverInterface;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Sqlite;

/**
 * An in-memory sqlite whose tryLock() answers are scripted, and whose connects, tryLock() calls and unlock() calls
 * are recorded: to replay a lock that is busy for a while, or a connection that dies as the lock is taken. Tells lost
 * connections apart like MySql, so ScriptedPdo::lost() is one.
 */
final class ScriptedDriver implements DriverInterface
{
    public int $connects = 0;

    public int $tryLocks = 0;

    /** @var list<PDO> the connection of each unlock() */
    public array $unlocked = [];

    /** @var list<bool|PDOException> consumed one per tryLock(): an empty list grants the lock */
    public array $answers = [];

    #[Override]
    public function connect(): PDO
    {
        ++$this->connects;

        return new Sqlite()->connect();
    }

    #[Override]
    public function isConnectionLost(PDOException $e): bool
    {
        return new MySql('app', 'root', '')->isConnectionLost($e);
    }

    #[Override]
    public function tryLock(PDO $pdo, string $name): bool
    {
        ++$this->tryLocks;
        $answer = array_shift($this->answers) ?? true;

        return $answer instanceof PDOException ? throw $answer : $answer;
    }

    #[Override]
    public function unlock(PDO $pdo, string $name): void
    {
        $this->unlocked[] = $pdo;
    }
}
