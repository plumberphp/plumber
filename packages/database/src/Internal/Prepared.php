<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use PDO;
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
     * @param bool $returnsRows whether it has result columns, which a schema change can make a reused statement
     * refuse (PostgreSQL: "cached plan must not change result type")
     */
    public function __construct(
        public readonly PDOStatement $statement,
        public readonly array $shape,
        public readonly bool $returnsRows = false,
    ) {}

    /**
     * Closes the cursor, which makes the statement ready to execute again, and unbinds its values: an idle statement
     * kept by a long-lived Database must not hold a request's data (a blob, a password hash) until its next run.
     */
    public function release(): void
    {
        $this->broken = true;
        $this->statement->closeCursor();
        foreach ($this->shape as $key) {
            $this->statement->bindValue($key, null, PDO::PARAM_NULL); // local: no round trip
        }

        $this->broken = false;
        $this->busy = false;
    }
}
