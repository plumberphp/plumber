<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database\Contract;

use IteratorAggregate;
use NandorDudas\Plumber\Database\ValueObject\Row;

/**
 * A forward-only result set.
 *
 * @extends IteratorAggregate<int, Row>
 */
interface RowsInterface extends IteratorAggregate
{
    /**
     * @return Row|null the next row, or null when there are no more
     */
    #[\NoDiscard]
    public function next(): ?Row;

    /**
     * @return list<Row> the remaining rows; closes the set
     */
    #[\NoDiscard]
    public function all(): array;

    public function close(): void;
}
