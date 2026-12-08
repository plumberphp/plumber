<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Contract;

use PDOException;

interface ConnectionInterface
{
    public bool $isConnected { get; }

    /**
     * @throws PDOException when the server can't be reached: infrastructure, not an expected failure.
     */
    public function connect(): void;

    public function disconnect(): void;
}
