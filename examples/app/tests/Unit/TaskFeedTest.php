<?php

declare(strict_types=1);

use App\Extension\RateLimit\{RateLimiting, Store\InMemoryRateLimitStore};
use App\Http\Controller\{EventController, PageController, TaskController};
use App\Shared\Contract\ClockInterface as Clock;
use App\Task\Contract\TaskRepositoryInterface as TaskRepository;
use App\Task\Dto\TaskDraft;
use App\Task\Entity\Task;
use App\Task\Enum\ChangeKind;
use App\Task\Error\TaskConflict;
use App\Task\Repository\PdoTaskRepository;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Tests\Support\Requests;

/**
 * The task feed on a private in-memory SQLite database: examples/app/database/002_tasks.sql is MySQL, so the tables
 * below are its SQLite counterparts.
 */
function taskRepository(int $keep = 10_000): PdoTaskRepository
{
    $db = new Database(new Sqlite());
    $db->execute(
        'CREATE TABLE tasks (id TEXT PRIMARY KEY, title TEXT NOT NULL, done INTEGER NOT NULL, rev INTEGER NOT NULL, created_at TEXT NOT NULL)',
    )->expect('A new database accepts the table.');
    $db->execute(
        'CREATE TABLE changes (seq INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, task_id TEXT NOT NULL, rev INTEGER NOT NULL, task TEXT)',
    )->expect('A new database accepts the table.');

    return new PdoTaskRepository($db, $keep);
}

const TASK_A = '11111111-1111-4111-8111-111111111111';

function taskDraft(string $title, bool $done = false, int $rev = 0, string $id = TASK_A): TaskDraft
{
    return TaskDraft::fromInput($id, ['title' => $title, 'done' => $done, 'rev' => $rev])->expect('A valid draft.');
}

function taskNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-12-10T10:00:00.123+00:00');
}

function taskApp(?PdoTaskRepository $repository = null, int $limit = 1_000, int $streams = 6): App
{
    $repository ??= taskRepository();
    $container = new Container();
    $container->set(TaskRepository::class, static fn(): TaskRepository => $repository);
    $container->set(Clock::class, static fn(): Clock => new class implements Clock {
        public function now(): DateTimeImmutable
        {
            return taskNow();
        }
    });
    $app = new App($container);
    $app->middleware(JsonBodyParser::class);
    $app->extend(new RateLimiting(limit: $limit, window: 60, streams: $streams, store: InMemoryRateLimitStore::class));
    $app->controllers(EventController::class, PageController::class, TaskController::class);

    return $app;
}

describe('PdoTaskRepository', function (): void {
    it('records every write in the change feed, in order', function (): void {
        $tasks = taskRepository();

        $created = $tasks->save(taskDraft('Write docs'), taskNow())->expect('A new task is stored.');
        $updated = $tasks->save(taskDraft('Write docs', true, 1), taskNow())->expect('The current revision wins.');
        expect($tasks->remove(TASK_A)->isOk())->toBeTrue();

        expect($created->rev)->toBe(1)
            ->and($created->createdAt)->toBe('2026-12-10T10:00:00.123Z')
            ->and($updated->rev)->toBe(2)
            ->and($updated->done)->toBeTrue()
            ->and($tasks->all())->toBe([]);

        $changes = $tasks->changesSince(0, 10);
        expect(array_map(static fn($c): array => [$c->seq, $c->kind, $c->rev], $changes))->toEqual([
            [1, ChangeKind::Upsert, 1],
            [2, ChangeKind::Upsert, 2],
            [3, ChangeKind::Delete, 3], // a tombstone is newer than the task it removes
        ])
            ->and($changes[1]->task)->toEqual($updated)
            ->and($changes[2]->task)->toBeNull()
            ->and($tasks->head())->toBe(3)
            ->and(count($tasks->changesSince(1, 1)))->toBe(1)
            ->and($tasks->changesSince(3, 10))->toBe([]);
    });

    it('refuses a write on a stale revision or a second create, and records nothing', function (): void {
        $tasks = taskRepository();
        expect($tasks->save(taskDraft('One'), taskNow())->isOk())->toBeTrue();

        $stale = $tasks->save(taskDraft('Two', false, 5), taskNow());
        $again = $tasks->save(taskDraft('Three'), taskNow());

        expect($stale->unwrapErr())->toEqual(new TaskConflict(TASK_A))
            ->and($again->unwrapErr())->toEqual(new TaskConflict(TASK_A))
            ->and($tasks->head())->toBe(1)
            ->and($tasks->find(TASK_A)->expect('Still there.')->title)->toBe('One');
    });

    it('deletes a task that is gone without a change', function (): void {
        $tasks = taskRepository();

        expect($tasks->remove(TASK_A)->isOk())->toBeTrue()->and($tasks->head())->toBe(0);
    });
});

describe('TaskDraft', function (): void {
    it('validates the title, done and rev', function (): void {
        expect(TaskDraft::fromInput(TASK_A, ['title' => '  Hi  '])->expect('Valid.')->title)->toBe('Hi');

        foreach ([['title' => ''], ['title' => str_repeat('x', 201)], ['title' => "a\u{202E}b"], ['title' => 'x', 'done' => 'yes'], ['title' => 'x', 'rev' => -1], ['title' => 'x', 'rev' => '1']] as $input) {
            expect(TaskDraft::fromInput(TASK_A, $input)->isErr())->toBeTrue();
        }
    });
});

describe('TaskController', function (): void {
    it('creates, updates, conflicts, validates and deletes over HTTP', function (): void {
        $app = taskApp();
        $url = '/api/tasks/' . TASK_A;

        $created = $app->handle(Requests::json('PUT', $url, ['title' => 'Ship it']));
        expect($created->getStatusCode())->toBe(201)
            ->and(Requests::decode($created))->toMatchArray(['id' => TASK_A, 'title' => 'Ship it', 'rev' => 1]);

        $updated = $app->handle(Requests::json('PUT', $url, ['title' => 'Ship it', 'done' => true, 'rev' => 1]));
        expect($updated->getStatusCode())->toBe(200)->and(Requests::decode($updated)['rev'])->toBe(2);

        $conflict = $app->handle(Requests::json('PUT', $url, ['title' => 'Late', 'rev' => 1]));
        expect($conflict->getStatusCode())->toBe(409)
            ->and(Requests::decode($conflict)['current'])->toMatchArray(['title' => 'Ship it', 'rev' => 2]);

        expect($app->handle(Requests::json('PUT', $url, ['title' => '']))->getStatusCode())->toBe(422);

        $index = Requests::decode($app->handle(Requests::make('GET', '/api/tasks')));
        expect($index['cursor'])->toBe(2)->and($index['items'])->toHaveCount(1);

        expect($app->handle(Requests::make('DELETE', $url))->getStatusCode())->toBe(204);
        expect($app->handle(Requests::make('DELETE', $url))->getStatusCode())->toBe(204);
        expect($app->handle(Requests::make('PUT', '/api/tasks/not-a-uuid'))->getStatusCode())->toBe(404);
    });

    it('streams hello, then the changes after the cursor, and resets a cursor from the future', function (): void {
        $tasks = taskRepository();
        $app = taskApp($tasks);
        $tasks->save(taskDraft('One'), taskNow())->expect('Stored.');
        $tasks->save(taskDraft('One', true, 1), taskNow())->expect('Stored.');

        $response = $app->handle(Requests::make('GET', '/api/tasks/stream', ['Last-Event-ID' => '1']));
        $body = $response->getBody();
        $hello = $body->read(8_192);
        $change = $body->read(8_192);
        $body->close();

        expect($response->getHeaderLine('Content-Type'))->toBe('text/event-stream')
            ->and($hello)->toBe("event: hello\nretry: 1000\ndata: {\"head\":2}\n\n")
            ->and($change)->toStartWith("id: 2\nevent: change\ndata: {\"seq\":2,\"kind\":\"upsert\",\"id\":\"" . TASK_A . '"');

        $reset = $app->handle(Requests::make('GET', '/api/tasks/stream')->withQueryParams(['cursor' => '99']));
        expect((string) $reset->getBody())->toBe("event: reset\nretry: 1000\ndata: {\"head\":2}\n\n");
    });
});

describe('abuse limits', function (): void {
    it('answers 429 to the writes of a caller past the rate limit', function (): void {
        $app = taskApp(limit: 2);
        $url = '/api/tasks/' . TASK_A;

        expect($app->handle(Requests::json('PUT', $url, ['title' => 'One']))->getStatusCode())->toBe(201)
            ->and($app->handle(Requests::json('PUT', $url, ['title' => 'One', 'rev' => 1]))->getStatusCode())->toBe(200);

        $limited = $app->handle(Requests::json('PUT', $url, ['title' => 'One', 'rev' => 2]));
        expect($limited->getStatusCode())->toBe(429)->and($limited->getHeaderLine('Retry-After'))->not->toBe('');
        expect($app->handle(Requests::make('DELETE', $url))->getStatusCode())->toBe(429);
    });

    it('answers 429 to a caller opening more streams than the cap', function (string $path): void {
        $app = taskApp(streams: 2);

        foreach ([1, 2] as $_) {
            $response = $app->handle(Requests::make('GET', $path));
            expect($response->getStatusCode())->toBe(200);
            $response->getBody()->close();
        }

        expect($app->handle(Requests::make('GET', $path))->getStatusCode())->toBe(429);
    })->with(['/api/tasks/stream', '/events']);

    it('keeps the change feed to the last rows', function (): void {
        $tasks = taskRepository(keep: 5);
        $tasks->save(taskDraft('v0'), taskNow())->expect('Stored.');

        foreach (range(1, 19) as $rev) {
            $tasks->save(taskDraft("v{$rev}", false, $rev), taskNow())->expect('Stored.');
        }

        $changes = $tasks->changesSince(0, 100);
        expect($tasks->head())->toBe(20)
            ->and(count($changes))->toBe(5)
            ->and($changes[0]->seq)->toBe(16)
            ->and($tasks->oldest())->toBe(16);
    });

    it('resets a stream whose cursor is behind the pruned rows, and resumes one that is not', function (): void {
        $tasks = taskRepository(keep: 5);
        $app = taskApp($tasks);
        $tasks->save(taskDraft('v0'), taskNow())->expect('Stored.');

        foreach (range(1, 19) as $rev) {
            $tasks->save(taskDraft("v{$rev}", false, $rev), taskNow())->expect('Stored.');
        }

        // rows 16..20 are kept: cursor 15 still has every change after it, cursor 14 lost row 15
        $stale = $app->handle(Requests::make('GET', '/api/tasks/stream')->withQueryParams(['cursor' => '14']));
        expect((string) $stale->getBody())->toBe("event: reset\nretry: 1000\ndata: {\"head\":20}\n\n");

        $current = $app->handle(Requests::make('GET', '/api/tasks/stream')->withQueryParams(['cursor' => '15']));
        $body = $current->getBody();
        $hello = $body->read(8_192);
        $body->close();
        expect($hello)->toBe("event: hello\nretry: 1000\ndata: {\"head\":20}\n\n");
    });
});

describe('PageController', function (): void {
    it('serves the live page as HTML with its security headers', function (): void {
        $response = taskApp()->handle(Requests::make('GET', '/live'));

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('Content-Type'))->toBe('text/html; charset=utf-8')
            ->and($response->getHeaderLine('Content-Security-Policy'))->toContain("default-src 'none'")
            ->and((string) $response->getBody())->toContain('rel="modulepreload"');
    });
});
