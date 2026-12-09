<?php

declare(strict_types=1);

namespace Plumber\Database\Contract;

use LogicException;
use PDOException;

interface ConnectionInterface
{
    public bool $isConnected { get; }

    /**
     * @throws PDOException when the server can't be reached: infrastructure, not an expected failure.
     */
    public function connect(): void;

    /**
     * Rolls back what the connection left open, and closes it; the next query connects again.
     *
     * @throws LogicException inside transaction(): the rest of the work would run outside it
     */
    public function disconnect(): void;
}
