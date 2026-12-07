<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Database;

use LogicException;
use NandorDudas\Plumber\Database\Contract\DatabaseInterface;
use NandorDudas\Plumber\Database\Contract\RowsInterface;
use NandorDudas\Plumber\Database\Error\ConstraintViolation;
use NandorDudas\Plumber\Database\Error\RowNotFound;
use NandorDudas\Plumber\Database\ValueObject\DatabaseConfig;
use NandorDudas\Result\Result;
use PDO;
use PDOException;
use PDOStatement;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * Connects lazily, on the first query.
 */
final class Database implements DatabaseInterface
{
    private const array DEFAULT_OPTIONS = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ];

    private ?PDO $pdo = null;

    #[\Override]
    public bool $isConnected {
        get => $this->pdo !== null;
    }

    public function __construct(
        private readonly DatabaseConfig $config,
    ) {}

    #[\Override]
    public function connect(): void
    {
        $this->pdo ??= new PDO(
            $this->config->dsn,
            $this->config->username,
            $this->config->password,
            $this->config->options + self::DEFAULT_OPTIONS,
        );
    }

    #[\Override]
    public function disconnect(): void
    {
        if ($this->pdo?->inTransaction() === true) {
            $this->pdo->rollBack();
        }

        $this->pdo = null;
    }

    #[\Override]
    #[\NoDiscard('a constraint violation would go unnoticed')]
    public function execute(string $sql, array $params = []): Result
    {
        try {
            return ok($this->run($sql, $params)->rowCount());
        } catch (PDOException $e) {
            $violation = ConstraintViolation::from($e);

            return $violation === null ? throw $e : err($violation);
        }
    }

    #[\Override]
    #[\NoDiscard]
    public function query(string $sql, array $params = []): RowsInterface
    {
        return new Rows($this->run($sql, $params));
    }

    #[\Override]
    #[\NoDiscard]
    public function fetchOne(string $sql, array $params = []): Result
    {
        $rows = $this->query($sql, $params);
        $row = $rows->next();
        $rows->close();

        return $row === null ? err(new RowNotFound($sql, $params)) : ok($row);
    }

    #[\Override]
    #[\NoDiscard]
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->all();
    }

    #[\Override]
    #[\NoDiscard]
    public function lastInsertId(?string $sequence = null): string
    {
        $id = $this->pdo()->lastInsertId($sequence);

        return $id === false ? throw new LogicException('The driver reported no insert ID.') : $id;
    }

    #[\Override]
    #[\NoDiscard('an Err rolled the transaction back')]
    public function transaction(callable $work): Result
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            throw new LogicException('Transactions cannot be nested.');
        }

        $pdo->beginTransaction();
        $committed = false;
        try {
            $result = $work($this);
            if ($result->isOk()) {
                $pdo->commit();
                $committed = true;
            }

            return $result;
        } finally {
            // The work may have ended the transaction itself (MySQL commits implicitly on DDL).
            if (!$committed && $this->pdo?->inTransaction() === true) {
                $pdo->rollBack();
            }
        }
    }

    private function pdo(): PDO
    {
        $this->connect();

        return $this->pdo ?? throw new LogicException('Not connected.');
    }

    /**
     * @param array<array-key, scalar|null> $params
     */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        if ($statement === false) {
            throw new LogicException("Can't prepare: {$sql}"); // only without ERRMODE_EXCEPTION
        }

        $statement->execute($params);

        return $statement;
    }
}
