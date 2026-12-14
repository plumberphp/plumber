<?php

declare(strict_types=1);

use App\Http\Controller\EventController;
use App\Realtime\Sse\EventStream;
use App\Shared\Contract\ClockInterface;
use Plumber\Http\Factory\HttpFactory;

describe('EventStream', function (): void {
    it('formats an event as one SSE message', function (): void {
        expect(EventStream::format(['id' => 3, 'event' => 'tick', 'data' => ['a' => 1]]))
            ->toBe("id: 3\nevent: tick\ndata: {\"a\":1}\n\n");
        expect(EventStream::format(['data' => "one\ntwo"]))->toBe("data: one\ndata: two\n\n");
    });

    it('flushes before it waits for the next event, never after the wait', function (): void {
        $log = [];
        $events = (static function () use (&$log): Generator {
            $log[] = 'make 1';
            yield ['data' => 1];
            $log[] = 'make 2';
            yield ['data' => 2];
        })();
        $stream = new EventStream($events, static function () use (&$log): void {
            $log[] = 'flush';
        });

        $chunks = [];

        while (!$stream->eof()) {
            $chunks[] = $stream->read(8_192);
        }

        expect($chunks)->toBe(["data: 1\n\n", "data: 2\n\n", ''])
            ->and($log)->toBe(['flush', 'make 1', 'flush', 'make 2', 'flush']);
    });

    it('flushes PHP\'s output buffer by default, which flush() alone leaves full', function (): void {
        // output_buffering (4096 in serversideup/php and php.ini-production) starts every web request with one.
        ob_start();
        ob_start();
        echo "data: 1\n\n";

        new EventStream((static fn(): Generator => yield ['data' => 2])())->read(8_192);

        $buffered = (string) ob_get_clean();
        $sent = (string) ob_get_clean();

        expect($buffered)->toBe('')->and($sent)->toBe("data: 1\n\n");
    });

    it('is a forward-only read stream', function (): void {
        $stream = new EventStream((static fn(): Generator => yield ['data' => 'x'])(), static fn() => null);

        expect($stream->isSeekable())->toBeFalse()
            ->and($stream->isWritable())->toBeFalse()
            ->and($stream->getSize())->toBeNull()
            ->and($stream->getMetadata())->toBe([])
            ->and($stream->getMetadata('uri'))->toBeNull()
            ->and((string) $stream)->toBe("data: x\n\n");

        foreach (['tell', 'rewind', fn() => $stream->seek(0), fn() => $stream->write('x')] as $call) {
            expect(is_string($call) ? fn() => $stream->{$call}() : $call)->toThrow(RuntimeException::class);
        }

        $stream->close();
        expect($stream->isReadable())->toBeFalse()->and($stream->eof())->toBeTrue()->and($stream->read(1))->toBe('');
        expect($stream->detach())->toBeNull();
    });
});

describe('EventController', function (): void {
    it('answers text/event-stream and resumes after Last-Event-ID', function (): void {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
            }
        };
        $request = new HttpFactory()
            ->createServerRequest('GET', '/events')
            ->withQueryParams(['count' => '3'])
            ->withHeader('Last-Event-ID', '2');

        $response = new EventController()->stream($request, $clock);

        expect($response->getHeaderLine('Content-Type'))->toBe('text/event-stream')
            ->and($response->getHeaderLine('Cache-Control'))->toBe('no-cache')
            ->and((string) $response->getBody())->toBe(
                "id: 3\nevent: tick\ndata: {\"tick\":3,\"time\":\"2026-01-01T00:00:00+00:00\"}\n\n",
            );
    });
});
