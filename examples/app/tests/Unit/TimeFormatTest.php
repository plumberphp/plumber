<?php

declare(strict_types=1);

use App\Shared\Enum\TimeFormat;

describe('TimeFormat', function (): void {
    // 03:04:05 at +02:00 is 01:04:05 UTC on the same day, which was a Friday.
    $time = new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('+02:00'));

    it('formats the time as ISO 8601 in its own offset, as a Unix timestamp, or as an HTTP date in GMT', function (
        TimeFormat $format,
        string|int $expected,
    ) use ($time): void {
        expect($format->format($time))->toBe($expected);
    })->with([
        'iso' => [TimeFormat::Iso, '2026-01-02T03:04:05+02:00'],
        'unix' => [TimeFormat::Unix, 1_767_315_845],
        'http' => [TimeFormat::Http, 'Fri, 02 Jan 2026 01:04:05 GMT'],
    ]);
});
