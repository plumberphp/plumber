<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Tests\Support;

use PDOStatement;

final class ScriptedStatement extends PDOStatement
{
    protected function __construct(
        private readonly ScriptedPdo $pdo,
    ) {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        ++$this->pdo->executes;
        if ($this->pdo->executeFailure !== null) {
            throw $this->pdo->executeFailure;
        }

        return parent::execute($params);
    }
}
