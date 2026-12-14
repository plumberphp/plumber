<?php

declare(strict_types=1);

namespace Bench;

/**
 * Server-side time per request, in worker mode: the time from FrankenPHP receiving the request
 * ($_SERVER['REQUEST_TIME_FLOAT']) to the end of the emitted response, so request creation, the framework and the
 * emitter count, and the network and oha do not. It does include the wait for a free PHP thread: a framework that is
 * the bottleneck queues, and the queue shows in its figure (at one connection there is none). The same start and end
 * for all three frameworks (worker.php records; Plumber's tuned loop, which owns its request loop, does the same
 * through a handler and an emitter decorator, see apps/plumber.php).
 *
 * A worker thread keeps its own histogram, in quarter-microsecond buckets, and GET /__bench_stats answers with it:
 * measure.php reads every thread before and after the load, and the difference is the load's. The stats request is
 * answered before the app and never recorded, so no checked response changes.
 */
final class Stats
{
    public const string PATH = '/__bench_stats';

    /** Buckets per microsecond, and the last bucket (100 ms): one resolution, and a request never lands outside. */
    private const int PER_US = 4;
    private const int LAST = 400_000;

    private static string $id = '';
    private static int $n = 0;
    private static float $sum = 0.0;

    /** @var array<int, int> bucket => requests */
    private static array $hist = [];

    public static function requested(): bool
    {
        return str_starts_with($_SERVER['REQUEST_URI'] ?? '', self::PATH);
    }

    /** Call once the response is out; the stats request itself is not a measurement. */
    public static function record(): void
    {
        $us = (microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1e6;
        $bucket = min(self::LAST, max(0, (int) ($us * self::PER_US)));
        ++self::$n;
        self::$sum += $us;
        self::$hist[$bucket] = (self::$hist[$bucket] ?? 0) + 1;
    }

    /**
     * This thread's id and counters. It waits 3 ms first, so a burst of stats requests spreads over every worker
     * thread instead of being answered by the first idle one.
     */
    public static function snapshot(): string
    {
        usleep(3_000);
        self::$id === '' && self::$id = bin2hex(random_bytes(4));

        return json_encode(['id' => self::$id, 'n' => self::$n, 'sum' => self::$sum, 'perUs' => self::PER_US, 'hist' => self::$hist], JSON_THROW_ON_ERROR);
    }
}
