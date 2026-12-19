<?php

declare(strict_types=1);

use Plumber\ValueObject\RetryPolicy;

describe('RetryPolicy', function (): void {
    it('defaults to 3 runs, 1 s then 2 s apart, capped at an hour', function (): void {
        $retry = new RetryPolicy();

        expect($retry->maxAttempts)->toBe(3)
            ->and($retry->backoffMs)->toBe(1_000)
            ->and($retry->maxBackoffMs)->toBe(3_600_000)
            ->and($retry->delayMs(1))->toBe(1_000)
            ->and($retry->delayMs(2))->toBe(2_000);
    });

    it('doubles the delay after each failed run', function (int $attempts, int $delay): void {
        expect(new RetryPolicy(backoffMs: 250)->delayMs($attempts))->toBe($delay);
    })->with([[1, 250], [2, 500], [3, 1_000], [4, 2_000], [5, 4_000]]);

    it('waits $backoffMs for an attempt count below 1', function (int $attempts): void {
        expect(new RetryPolicy(backoffMs: 250)->delayMs($attempts))->toBe(250);
    })->with([0, -1, PHP_INT_MIN]);

    it('caps the delay at maxBackoffMs', function (): void {
        $retry = new RetryPolicy(backoffMs: 1_000, maxBackoffMs: 2_500);

        expect($retry->delayMs(2))->toBe(2_000)
            ->and($retry->delayMs(3))->toBe(2_500)
            ->and($retry->delayMs(PHP_INT_MAX))->toBe(2_500);
    });

    it('stops doubling after 20 times, so a high attempt count cannot overflow the shift', function (): void {
        $retry = new RetryPolicy(backoffMs: 1, maxBackoffMs: PHP_INT_MAX);

        expect($retry->delayMs(21))->toBe(1 << 20)
            ->and($retry->delayMs(PHP_INT_MAX))->toBe(1 << 20);
    });

    it('answers maxBackoffMs, an int, when the doubled delay passes PHP_INT_MAX', function (): void {
        $retry = new RetryPolicy(backoffMs: PHP_INT_MAX >> 4, maxBackoffMs: PHP_INT_MAX);

        expect($retry->delayMs(30))->toBe(PHP_INT_MAX);
    });

    it('never waits with a zero backoff', function (): void {
        expect(new RetryPolicy(backoffMs: 0)->delayMs(5))->toBe(0);
    });

    it('refuses values a queue cannot use', function (array $arguments, string $message): void {
        expect(fn() => new RetryPolicy(...$arguments))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'no run' => [['maxAttempts' => 0], 'maxAttempts must be at least 1, got 0.'],
        'negative backoff' => [['backoffMs' => -1], 'backoffMs must not be negative, got -1.'],
        'cap below backoff' => [
            ['backoffMs' => 2_000, 'maxBackoffMs' => 1_000],
            'maxBackoffMs must be at least backoffMs (2000), got 1000.',
        ],
    ]);
});
