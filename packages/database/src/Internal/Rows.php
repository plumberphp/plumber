<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use Generator;
use LogicException;
use PDO;
use PDOStatement;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Database\ValueObject\Row;

/**
 * The result set Database::query() returns, behind RowsInterface.
 *
 * @internal use RowsInterface
 */
final class Rows implements RowsInterface
{
    private bool $closed = false;

    private readonly Prepared $prepared;

    /**
     * @param Prepared|null $prepared the statement's entry in Statements, made ready to run again by close()
     */
    public function __construct(
        private readonly PDOStatement $statement,
        ?Prepared $prepared = null,
    ) {
        $this->prepared = $prepared ?? new Prepared($statement, []);
    }

    #[\Override]
    #[\NoDiscard]
    public function next(): ?Row
    {
        $this->ensureOpen();
        /** @var array<string, mixed>|false $columns */
        $columns = $this->statement->fetch(PDO::FETCH_ASSOC);

        return $columns === false ? null : new Row($columns);
    }

    #[\Override]
    #[\NoDiscard]
    public function all(): array
    {
        $this->ensureOpen();
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->statement->fetchAll(PDO::FETCH_ASSOC);
        $this->close();

        return array_map(
            /** @param array<string, mixed> $columns */
            static fn(array $columns): Row => new Row($columns),
            $rows,
        );
    }

    /**
     * @return Generator<int, Row>
     */
    #[\Override]
    public function getIterator(): Generator
    {
        try {
            $this->ensureOpen();
            /** @var array<string, mixed>|false $columns */
            while (($columns = $this->statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                yield new Row($columns);
                $this->ensureOpen(); // a close() inside the loop ends it with the error next() gives
            }
        } finally {
            $this->close();
        }
    }

    #[\Override]
    public function close(): void
    {
        if (!$this->closed) {
            $this->prepared->release();
            $this->closed = true;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new LogicException('The result set is closed.');
        }
    }
}
