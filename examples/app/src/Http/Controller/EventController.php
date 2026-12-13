<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Realtime\Sse\EventStream;
use App\Shared\Contract\ClockInterface;
use App\Shared\Enum\TimeFormat;
use Generator;
use Plumber\Http\Enum\Method;
use Plumber\Http\Message\Response;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class EventController
{
    /**
     * Server-Sent Events: one `tick` per second, `?count=` of them (default 10, at most 60). A browser's
     * EventSource reconnects on its own and sends Last-Event-ID, so the count resumes where it stopped.
     *
     * Try: `curl -N localhost:8080/events`
     */
    #[Route(Method::Get, '/events', name: 'events')]
    public function stream(ServerRequestInterface $request, ClockInterface $clock): ResponseInterface
    {
        $query = $request->getQueryParams();
        $count = max(1, min(60, (int) ($query['count'] ?? 10)));
        $last = max(0, min($count, (int) $request->getHeaderLine('last-event-id')));

        return new Response(
            headers: [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no', // nginx: don't buffer the stream
            ],
            body: new EventStream($this->ticks($clock, $last + 1, $count)),
        );
    }

    /**
     * @return Generator<int, array{data: array{tick: int, time: string|int}, event: string, id: int}>
     */
    private function ticks(ClockInterface $clock, int $from, int $to): Generator
    {
        for ($tick = $from; $tick <= $to; $tick++) {
            yield [
                'id' => $tick,
                'event' => 'tick',
                'data' => ['tick' => $tick, 'time' => TimeFormat::Iso->format($clock->now())],
            ];

            if ($tick < $to) {
                sleep(1);
            }
        }
    }
}
