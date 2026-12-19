<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\{
    Extension\RateLimit\Middleware\StreamThrottle,
    Extension\RateLimit\Middleware\Throttle,
    Realtime\Sse\EventStream,
    Shared\Contract\ClockInterface as Clock,
    Shared\Enum\TimeFormat
};
use Generator;
use Plumber\{Http\Enum\Method, Http\Message\Response, Routing\Attribute\Route};
use Psr\{Http\Message\ResponseInterface, Http\Message\ServerRequestInterface as Request};

final readonly class EventController
{
    // #region stream
    /**
     * Server-Sent Events: one `tick` per second, `?count=` of them (default 10, at most 60). A browser's
     * EventSource reconnects on its own and sends Last-Event-ID, so the count resumes where it stopped.
     *
     * Try: `curl -N localhost:8080/events`
     */
    #[Route(Method::Get, '/events', name: 'events', middleware: [Throttle::class, StreamThrottle::class])]
    public function stream(Request $request, Clock $clock): ResponseInterface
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

    // #endregion stream

    /**
     * @return Generator<int, array{data: array{tick: int, time: string|int}, event: string, id: int}>
     */
    private function ticks(Clock $clock, int $from, int $to): Generator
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
