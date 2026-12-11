<?php

declare(strict_types=1);

namespace App\Extension\Tracing\ValueObject;

/**
 * W3C Trace Context (https://www.w3.org/TR/trace-context/): the trace a request belongs to, and this server's span
 * in it. The traceparent header carries it between services: 00-{trace-id}-{parent-id}-{flags}.
 */
final readonly class TraceContext
{
    private const string HEADER = '/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/';

    /**
     * @param non-empty-string $traceId 32 hex digits, the same in every service of the trace
     * @param non-empty-string $spanId 16 hex digits, this server's part
     * @param ?non-empty-string $parentId the caller's span, null when this server started the trace
     */
    private function __construct(
        public string $traceId,
        public string $spanId,
        public ?string $parentId,
        public bool $sampled,
    ) {}

    /**
     * Continues the caller's trace when its traceparent is valid, or starts one. An all-zero id is invalid (the
     * spec's rule), and so is a future version this parser does not know: both start a new trace.
     */
    public static function fromHeader(string $traceparent): self
    {
        $m = [];
        if (
            preg_match(self::HEADER, strtolower(trim($traceparent)), $m) !== 1
            || $m[1] === str_repeat('0', times: 32)
            || $m[2] === str_repeat('0', times: 16)
        ) {
            return new self(self::id(16), self::id(8), null, sampled: true);
        }

        /** @var array{1: non-empty-string, 2: non-empty-string, 3: non-empty-string} $m the pattern matched */
        return new self($m[1], self::id(8), $m[2], sampled: (hexdec($m[3]) & 1) === 1);
    }

    /**
     * The header to send on an outgoing call (to make this server's span its parent), or back as traceresponse.
     */
    public function header(): string
    {
        return sprintf('00-%s-%s-%s', $this->traceId, $this->spanId, $this->sampled ? '01' : '00');
    }

    /**
     * @return non-empty-string
     */
    private static function id(int $bytes): string
    {
        return bin2hex(random_bytes(max(1, $bytes)));
    }
}
