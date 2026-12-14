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
    public function closeCursor(): bool
    {
        ++$this->pdo->closes;

        return parent::closeCursor();
    }
}
