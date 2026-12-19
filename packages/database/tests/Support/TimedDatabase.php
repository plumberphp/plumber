<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Support;

use Closure;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Contract\RowsInterface;
use Plumber\Result\Result;

/**
 * The decorator the "Timing queries" section of docs/query.md links to: it times every statement, those of the work
 * of transaction() and lock() too.
 */
final class TimedDatabase implements DatabaseInterface
{
    public bool $isConnected {
        get => $this->db->isConnected;
    }

    /** @param Closure(string $sql, float $milliseconds): void $onQuery */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Closure $onQuery,
    ) {}

    public function execute(string $sql, array $params = []): Result
    {
        return $this->timed($sql, fn(): Result => $this->db->execute($sql, $params));
    }

    public function query(string $sql, array $params = []): RowsInterface
    {
        return $this->timed($sql, fn(): RowsInterface => $this->db->query($sql, $params));
    }

    public function fetchOne(string $sql, array $params = []): Result
    {
        return $this->timed($sql, fn(): Result => $this->db->fetchOne($sql, $params));
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->timed($sql, fn(): array => $this->db->fetchAll($sql, $params));
    }

    public function transaction(callable $work): Result
    {
        return $this->db->transaction(fn(): Result => $work($this));
    }

    public function lock(string $name, callable $work, int $timeout = 0): Result
    {
        return $this->db->lock($name, fn(): Result => $work($this), $timeout);
    }

    public function lastInsertId(?string $sequence = null): int
    {
        return $this->db->lastInsertId($sequence);
    }

    public function script(string $sql): void
    {
        $this->timed($sql, fn() => $this->db->script($sql));
    }

    public function connect(): void
    {
        $this->db->connect();
    }

    public function disconnect(): void
    {
        $this->db->disconnect();
    }

    public function reset(): void
    {
        $this->db->reset();
    }

    /**
     * @template T
     * @param Closure(): T $run
     * @return T
     */
    private function timed(string $sql, Closure $run): mixed
    {
        $start = hrtime(true);
        try {
            return $run();
        } finally {
            ($this->onQuery)($sql, (hrtime(true) - $start) / 1e6);
        }
    }
}

