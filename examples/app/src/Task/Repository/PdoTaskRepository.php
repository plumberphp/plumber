<?php

declare(strict_types=1);

namespace App\Task\Repository;

use App\Task\Contract\TaskRepositoryInterface as TaskRepository;
use App\Task\Dto\TaskDraft;
use App\Task\Entity\{Change, Task};
use App\Task\Enum\ChangeKind;
use App\Task\Error\TaskConflict;
use DateTimeImmutable;
use DateTimeZone;
use Plumber\{Database\Contract\DatabaseInterface as Database, Database\ValueObject\Row, Result\Result};

use function Plumber\{Result\err, Result\ok};

final readonly class PdoTaskRepository implements TaskRepository
{
    /**
     * Writers take turns. An auto-increment `seq` is handed out when a transaction inserts, not when it commits,
     * so with two writers a higher `seq` can become visible first and a reader that has moved past it would
     * never see the lower one. One writer at a time makes commit order the `seq` order.
     */
    private const string WRITE_LOCK = 'tasks.write';

    private const int LOCK_TIMEOUT = 5;

    /** @param positive-int $keep rows of the change feed kept: a client further behind than that reloads the snapshot */
    public function __construct(
        private Database $db,
        private int $keep = 10_000,
    ) {}

    #[\Override]
    public function head(): int
    {
        return $this->db
            // Not COALESCE(MAX(seq), 0): MariaDB widens BIGINT UNSIGNED mixed with a signed 0 to DECIMAL, a string.
            ->fetchOne(<<<'SQL'
                SELECT
                  MAX(seq) AS head
                FROM
                  changes
                SQL)
            ->map(static fn(Row $row): int => $row->isNull('head') ? 0 : $row->int('head'))
            ->expect('An aggregate always returns a row.');
    }

    #[\Override]
    public function oldest(): int
    {
        return $this->db
            ->fetchOne(<<<'SQL'
                SELECT
                  MIN(seq) AS oldest
                FROM
                  changes
                SQL)
            ->map(static fn(Row $row): int => $row->isNull('oldest') ? 0 : $row->int('oldest'))
            ->expect('An aggregate always returns a row.');
    }

    #[\Override]
    public function all(): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(<<<'SQL'
            SELECT
              id,
              title,
              done,
              rev,
              created_at
            FROM
              tasks
            ORDER BY
              created_at DESC,
              id
            SQL));
    }

    #[\Override]
    #[\NoDiscard]
    public function find(string $id): Result
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      id,
                      title,
                      done,
                      rev,
                      created_at
                    FROM
                      tasks
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => $id],
            )
            ->map(self::hydrate(...));
    }

    #[\Override]
    #[\NoDiscard]
    public function save(TaskDraft $draft, DateTimeImmutable $now): Result
    {
        return $this->db->lock(
            self::WRITE_LOCK,
            fn(Database $db): Result => $db->transaction(fn(Database $tx): Result => $this->write($tx, $draft, $now)),
            self::LOCK_TIMEOUT,
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function remove(string $id): Result
    {
        return $this->db->lock(
            self::WRITE_LOCK,
            fn(Database $db): Result => $db->transaction(function (Database $tx) use ($id): Result {
                $rev = $tx
                    ->fetchOne(
                        <<<'SQL'
                            SELECT
                              rev
                            FROM
                              tasks
                            WHERE 1=1
                              AND id = :id
                            SQL,
                        ['id' => $id],
                    )
                    ->map(static fn(Row $row): int => $row->int('rev'))
                    ->unwrapOr(0);

                if ($rev > 0) {
                    $tx
                        ->execute(
                            <<<'SQL'
                                DELETE FROM
                                  tasks
                                WHERE 1=1
                                  AND id = :id
                                SQL,
                            ['id' => $id],
                        )
                        ->expect('Nothing references a task.');
                    $this->record($tx, ChangeKind::Delete, $id, $rev + 1, null);
                }

                return ok(null);
            }),
            self::LOCK_TIMEOUT,
        );
    }

    #[\Override]
    public function changesSince(int $seq, int $limit): array
    {
        return array_map(
            static function (Row $row): Change {
                $task = $row->isNull('task') ? null : self::fromJson($row->string('task'));

                return new Change(
                    $row->int('seq'),
                    $row->enum('kind', ChangeKind::class),
                    $row->string('task_id'),
                    $row->int('rev'),
                    $task,
                );
            },
            $this->db->fetchAll(
                <<<'SQL'
                    SELECT
                      seq,
                      kind,
                      task_id,
                      rev,
                      task
                    FROM
                      changes
                    WHERE 1=1
                      AND seq > :seq
                    ORDER BY
                      seq
                    LIMIT
                      :limit
                    SQL,
                [
                    'seq' => $seq,
                    'limit' => $limit,
                ],
            ),
        );
    }

    /**
     * @return Result<Task, TaskConflict>
     */
    private function write(Database $db, TaskDraft $draft, DateTimeImmutable $now): Result
    {
        $params = ['id' => $draft->id, 'title' => $draft->title, 'done' => $draft->done];

        // Compare-and-swap in one statement: no row matched means someone else wrote first.
        $written = $draft->baseRev === 0 ? $db->execute(<<<'SQL'
                INSERT INTO
                  tasks (id, title, done, rev, created_at)
                VALUES
                  (:id, :title, :done, 1, :created_at)
                SQL, $params
            + [
                'created_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
            ]) : $db->execute(<<<'SQL'
                UPDATE
                  tasks
                SET
                  title = :title,
                  done = :done,
                  rev = rev + 1
                WHERE 1=1
                  AND id = :id
                  AND rev = :rev
                SQL, $params + ['rev' => $draft->baseRev]);

        if ($written->unwrapOr(0) === 0) {
            return err(new TaskConflict($draft->id));
        }

        $task = $db
            ->fetchOne(
                <<<'SQL'
                    SELECT
                      id,
                      title,
                      done,
                      rev,
                      created_at
                    FROM
                      tasks
                    WHERE 1=1
                      AND id = :id
                    SQL,
                ['id' => $draft->id],
            )
            ->map(self::hydrate(...))
            ->expect('The row was just written.');
        $this->record($db, ChangeKind::Upsert, $task->id, $task->rev, $task);

        return ok($task);
    }

    private function record(Database $db, ChangeKind $kind, string $id, int $rev, ?Task $task): void
    {
        $db
            ->execute(
                <<<'SQL'
                    INSERT INTO
                      changes (kind, task_id, rev, task)
                    VALUES
                      (:kind, :task_id, :rev, :task)
                    SQL,
                [
                    'kind' => $kind,
                    'task_id' => $id,
                    'rev' => $rev,
                    'task' => $task === null ? null : json_encode($task, JSON_THROW_ON_ERROR),
                ],
            )
            ->expect('The change feed has no constraints to violate.');

        // Under the write lock, so this is the newest row: everything older than the last $keep goes.
        $db
            ->execute(
                <<<'SQL'
                    DELETE FROM
                      changes
                    WHERE 1=1
                      AND seq <= :cutoff
                    SQL,
                ['cutoff' => (int) $db->lastInsertId() - $this->keep],
            )
            ->expect('Deleting rows has no constraints to violate.');
    }

    private static function hydrate(Row $row): Task
    {
        return new Task(
            $row->string('id'),
            $row->string('title'),
            $row->bool('done'),
            $row->int('rev'),
            new DateTimeImmutable($row->string('created_at'), new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        );
    }

    private static function fromJson(string $json): Task
    {
        /** @var array{id: string, title: string, done: bool, rev: int, createdAt: string} $data written by record() */
        $data = json_decode($json, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

        return new Task($data['id'], $data['title'], $data['done'], $data['rev'], $data['createdAt']);
    }
}
