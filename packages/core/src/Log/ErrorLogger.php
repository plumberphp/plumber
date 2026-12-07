<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Log;

use DateTimeInterface;
use Override;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * PSR-3 logger that writes one `[level] message` line per record through error_log() (stderr under the CLI and
 * FrankenPHP). A Throwable in `$context['exception']` is appended with its stack trace.
 */
final class ErrorLogger extends AbstractLogger
{
    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $line = sprintf(
            '[%s] %s',
            is_scalar($level) ? (string) $level : get_debug_type($level),
            self::interpolate((string) $message, $context),
        );

        $exception = $context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $line .= "\n" . $exception->__toString();
        }

        error_log($line);
    }

    /**
     * Replaces `{key}` placeholders with the stringified context values (PSR-3 §1.2).
     *
     * @param array<array-key, mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        $replace = [];
        foreach ($context as $key => $value) {
            $replace['{' . $key . '}'] = match (true) {
                is_string($value), is_int($value), is_float($value), $value instanceof Stringable => (string) $value,
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => 'null',
                $value instanceof DateTimeInterface => $value->format(DATE_RFC3339),
                is_object($value) => '[object ' . $value::class . ']',
                default => '[' . get_debug_type($value) . ']',
            };
        }

        return strtr($message, $replace);
    }
}
