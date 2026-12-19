<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Extension\RateLimit\Middleware\{StreamThrottle, Throttle};
use App\Realtime\Sse\EventStream;
use App\Shared\Contract\ClockInterface as Clock;
use App\Task\Contract\TaskRepositoryInterface as TaskRepository;
use App\Task\Dto\TaskDraft;
use App\Task\Entity\Task;
use App\Task\Error\{InvalidTask, TaskConflict};
use Generator;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Message\Response;
use Plumber\Http\Responder;
use Plumber\Routing\Attribute\Route;
use Psr\{Http\Message\ResponseInterface, Http\Message\ServerRequestInterface as Request};

/**
 * A realtime collection, Firebase style: read a snapshot with its cursor, write through REST, and tail the change
 * feed from that cursor. Every write is a change in a log, so a stream that drops resumes exactly where it was.
 *
 * DEMO, NO AUTH: anyone who can reach these routes may write and delete tasks. The abuse limits are per client
 * address only (Throttle on every route, StreamThrottle on the stream, the change log pruned to its last rows).
 * Before this goes anywhere real, put `Authenticate` (and a `RequireScope`) in front of the writes, as `/v1` does.
 */
final readonly class TaskController
{
    /** Clients choose their ids (a UUID) so a create can be retried: the same PUT twice is a conflict, not a copy. */
    private const string ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** The longest a stream lives. A worker is tied up per open stream, so they are recycled; clients resume. */
    private const int STREAM_SECONDS = 55;

    private const int HEARTBEAT_SECONDS = 15;

    private const int POLL_MICROSECONDS = 200_000;

    /** How soon an SSE client reconnects after the stream ends. */
    private const int RETRY_MILLISECONDS = 1_000;

    public function __construct(
        private TaskRepository $tasks,
        private Responder $respond,
        private Clock $clock,
    ) {}

    /**
     * @return array{cursor: int, items: list<Task>}
     */
    #[Route(Method::Get, '/api/tasks', name: 'tasks.index', middleware: [Throttle::class])]
    public function index(): array
    {
        $cursor = $this->tasks->head(); // before the list: see TaskRepository::all()

        return ['cursor' => $cursor, 'items' => $this->tasks->all()];
    }

    /**
     * Body `{title, done, rev}`: `rev` is the revision the client saw (0 to create). 409 carries the current task
     * so the client can show what won.
     */
    #[Route(Method::Put, '/api/tasks/{id:' . self::ID . '}', name: 'tasks.save', middleware: [Throttle::class])]
    public function save(string $id, Request $request): ResponseInterface
    {
        $input = $request->getParsedBody();

        return TaskDraft::fromInput($id, is_array($input) ? $input : [])->match(
            ok: fn(TaskDraft $draft): ResponseInterface => $this->tasks
                ->save($draft, $this->clock->now())
                ->match(
                    ok: fn(Task $task): ResponseInterface => $this->respond->json(
                        $task,
                        $draft->baseRev === 0 ? Status::Created : Status::Ok,
                    ),
                    err: fn(TaskConflict|LockNotAcquired $error): ResponseInterface => (
                        $error instanceof TaskConflict
                            ? $this->respond->json([
                                'error' => 'Out of date.',
                                'current' => $this->tasks->find($id)->unwrapOr(null),
                            ], Status::Conflict)
                            : throw new HttpException(Status::ServiceUnavailable, 'Busy, try again.')
                    ),
                ),
            err: fn(InvalidTask $error): ResponseInterface => $this->respond->json([
                'errors' => $error->errors,
            ], Status::UnprocessableContent),
        );
    }

    #[Route(Method::Delete, '/api/tasks/{id:' . self::ID . '}', name: 'tasks.delete', middleware: [Throttle::class])]
    public function delete(string $id): ResponseInterface
    {
        return $this->tasks
            ->remove($id)
            ->match(
                ok: fn(): ResponseInterface => $this->respond->noContent(),
                err: static fn(LockNotAcquired $_): never => throw new HttpException(
                    Status::ServiceUnavailable,
                    'Busy, try again.',
                ),
            );
    }

    /**
     * Server-Sent Events: every change after the cursor, then new ones as they are written. The cursor is
     * `Last-Event-ID` (a reconnecting EventSource sends it) or `?cursor=` (the first connect, after a snapshot).
     *
     * Try: `curl -N 'localhost:8080/api/tasks/stream?cursor=0'`
     */
    // #region stream
    #[Route(
        Method::Get,
        '/api/tasks/stream',
        name: 'tasks.stream',
        middleware: [Throttle::class, StreamThrottle::class],
    )]
    public function stream(Request $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $header = $request->getHeaderLine('last-event-id');
        $cursor = max(0, (int) ($header !== '' ? $header : $query['cursor'] ?? 0));

        return new Response(headers: [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ], body: new EventStream($this->changes($cursor)));
    }

    // #endregion stream

    /**
     * @return Generator<int, array{data: mixed, event?: string, id?: string|int, retry?: int}>
     */
    private function changes(int $cursor): Generator
    {
        // `hello` tells the client the stream is up (and to retry fast); `reset` that its cursor is from another
        // life of the data (a wiped database) or behind the pruned rows, so it must load a snapshot again.
        $head = $this->tasks->head();
        $stale = $cursor > $head || $cursor < ($this->tasks->oldest() - 1);
        yield [
            'event' => $stale ? 'reset' : 'hello',
            'retry' => self::RETRY_MILLISECONDS,
            'data' => ['head' => $head],
        ];

        if ($stale) {
            return;
        }

        // max_execution_time (30 s by default) would kill a stream that is meant to live longer than that.
        set_time_limit(self::STREAM_SECONDS + 10);
        $until = time() + self::STREAM_SECONDS;
        $beat = time();

        while (time() < $until) {
            $batch = $this->tasks->changesSince($cursor, 100);

            foreach ($batch as $change) {
                $cursor = $change->seq;
                $beat = time();

                yield ['id' => $change->seq, 'event' => 'change', 'data' => $change];
            }

            if ($batch !== []) {
                continue; // maybe more behind this page
            }

            if ((time() - $beat) >= self::HEARTBEAT_SECONDS) {
                $beat = time();

                yield ['event' => 'ping', 'data' => new \stdClass()]; // keeps proxies from closing an idle stream
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }
}
