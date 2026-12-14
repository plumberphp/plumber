<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use PDOException;
use PDOStatement;

final class ScriptedStatement extends PDOStatement
{
    protected function __construct(
        private readonly ScriptedPdo $pdo,
    ) {}

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        if ($this->pdo->bindFailure !== null) {
            throw $this->pdo->bindFailure;
        }

        return parent::bindValue($param, $value, $type);
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        ++$this->pdo->executes;
        $this->pdo->refuseWhenAborted();

        try {
            if ($this->pdo->nextExecuteFailure !== null) {
                $failure = $this->pdo->nextExecuteFailure;
                $this->pdo->nextExecuteFailure = null;

                throw $failure;
            }

            if ($this->pdo->executeFailure !== null) {
                throw $this->pdo->executeFailure;
            }

            return parent::execute($params);
        } catch (PDOException $e) {
            $this->pdo->statementFailed();

            throw $e;
        }
    }

    #[\Override]
    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->fetching(fn(): mixed => parent::fetch($mode, $cursorOrientation, $cursorOffset));
    }

    #[\Override]
    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->fetching(fn(): array => parent::fetchAll($mode, ...$args));
    }

    /**
     * A fetch that fails (scripted, or a real SQLite error raised while stepping to a later row) aborts the transaction
     * like a failed execute().
     *
     * @template T
     *
     * @param \Closure(): T $fetch
     *
     * @return T
     */
    private function fetching(\Closure $fetch): mixed
    {
        $this->pdo->refuseWhenAborted();

        try {
            if ($this->pdo->nextFetchFailure !== null) {
                $failure = $this->pdo->nextFetchFailure;
                $this->pdo->nextFetchFailure = null;

                throw $failure;
            }

            return $fetch();
        } catch (PDOException $e) {
            $this->pdo->statementFailed();

            throw $e;
        }
    }

    #[\Override]
    public function closeCursor(): bool
    {
        ++$this->pdo->closes;
        if ($this->pdo->closeFailure !== null) {
            throw $this->pdo->closeFailure;
        }

        return parent::closeCursor();
    }
}
