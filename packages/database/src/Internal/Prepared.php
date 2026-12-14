<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use PDOStatement;

/**
 * A prepared statement Database runs, and what it was last executed with.
 *
 * @internal used by Database, Statements and Rows
 */
final class Prepared
{
    /** Whether a result set of it is still open: it can't be executed again before it is released. */
    public bool $busy = true;

    /** Set while closing its cursor: a close that failed leaves it set, and the statement is not reused. */
    public bool $broken = false;

    /**
     * @param list<int|string> $shape the parameter keys it was executed with: a reused statement keeps the values
     * bound by its last execution, so it only runs again with the same keys, each of which is bound anew
     */
    public function __construct(
        public readonly PDOStatement $statement,
        public readonly array $shape,
    ) {}

    /**
     * Closes the cursor, which makes the statement ready to execute again.
     */
    public function release(): void
    {
        $this->broken = true;
        $this->statement->closeCursor();
        $this->broken = false;
        $this->busy = false;
    }
}
