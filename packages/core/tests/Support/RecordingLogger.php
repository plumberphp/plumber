<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support;

use Override;
use Psr\Log\AbstractLogger;
use Stringable;

/** Keeps every record in memory; optionally fails, to exercise error paths. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    public function __construct(
        private readonly bool $failing = false,
    ) {}

    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($this->failing) {
            throw new \RuntimeException("logger down\nline two");
        }

        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    public function at(string $level): array
    {
        return array_values(array_filter($this->records, static fn(array $r): bool => $r['level'] === $level));
    }
}
