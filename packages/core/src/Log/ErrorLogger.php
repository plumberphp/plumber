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
 * FrankenPHP). A Throwable in `$context['exception']` is appended with its stack trace and causes. Control
 * characters in the message, context values and exception messages are escaped.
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
        for (
            $cause = 'Exception';
            $exception instanceof Throwable;
            $cause = 'Caused by', $exception = $exception->getPrevious()
        ) {
            $line .= sprintf(
                "\n%s: %s: %s in %s:%d\n%s",
                $cause,
                $exception::class,
                self::escape($exception->getMessage()),
                $exception->getFile(),
                $exception->getLine(),
                $exception->getTraceAsString(),
            );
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
            $replace['{' . $key . '}'] = self::escape(match (true) {
                is_string($value), is_int($value), is_float($value), $value instanceof Stringable => (string) $value,
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => 'null',
                $value instanceof DateTimeInterface => $value->format(DATE_RFC3339),
                is_object($value) => '[object ' . $value::class . ']',
                default => '[' . get_debug_type($value) . ']',
            });
        }

        // The message is escaped too: a caller may have built it from request data ("user $name").
        return strtr(self::escape($message), $replace);
    }

    /**
     * Control characters in logged data (a request path, an exception message) are escaped, so a value can't forge
     * a log line of its own.
     */
    private static function escape(string $value): string
    {
        return addcslashes($value, characters: "\0..\37\177");
    }
}
