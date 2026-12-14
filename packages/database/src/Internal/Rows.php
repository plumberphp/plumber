<?php

declare(strict_types=1);

namespace Plumber\Database\Internal;

use Generator;
use LogicException;
use PDO;
use PDOException;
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
     * @param \Closure(): mixed|null $onFailure called when a fetch, or the close of the cursor, fails: PostgreSQL
     * aborts an open transaction then, which Database::transaction() has to know
     */
    public function __construct(
        private readonly PDOStatement $statement,
        ?Prepared $prepared = null,
        private readonly ?\Closure $onFailure = null,
    ) {
        $this->prepared = $prepared ?? new Prepared($statement, []);
    }

    #[\Override]
    #[\NoDiscard]
    public function next(): ?Row
    {
        $this->ensureOpen();
        try {
            /** @var array<string, mixed>|false $columns */
            $columns = $this->statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->fail($e);
        }

        return $columns === false ? null : new Row($columns);
    }

    #[\Override]
    #[\NoDiscard]
    public function all(): array
    {
        $this->ensureOpen();
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->fail($e);
        }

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
            while (true) {
                try {
                    /** @var array<string, mixed>|false $columns */
                    $columns = $this->statement->fetch(PDO::FETCH_ASSOC);
                } catch (PDOException $e) {
                    $this->fail($e);
                }

                if ($columns === false) {
                    break;
                }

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
            $this->closed = true; // also when the release fails: the destructor must not throw it again
            try {
                $this->prepared->release();
            } catch (PDOException $e) {
                $this->fail($e);
            }
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function fail(PDOException $e): never
    {
        if ($this->onFailure !== null) {
            ($this->onFailure)();
        }

        throw $e;
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new LogicException('The result set is closed.');
        }
    }
}
