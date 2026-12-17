<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use Closure;
use Plumber\Codegen\Actions;
use Plumber\Codegen\Error\GenerationFailed;
use Plumber\Result\Result;

use function Plumber\Result\err;
use function Plumber\Result\ok;
use function restore_error_handler;
use function set_error_handler;

/**
 * @internal
 */
final class Output
{
    /**
     * @param array<string, string> $files path => code
     *
     * @return Result<list<string>, GenerationFailed>
     */
    public static function stale(string $target, array $files): Result
    {
        $stale = [];
        foreach ($files as $path => $code) {
            is_file($path) && file_get_contents($path) === $code || ($stale[] = $path);
        }
        foreach (glob($target . '/*.php') ?: [] as $old) {
            isset($files[$old]) || !str_contains((string) file_get_contents($old), Actions::MARKER) || ($stale[] =
                $old);
        }

        return $stale === []
            ? ok(array_keys($files))
            : err(new GenerationFailed('Out of date, run plumber-codegen again: ' . implode(', ', $stale)));
    }

    /**
     * @param array<string, string> $files path => code
     *
     * @return Result<list<string>, GenerationFailed>
     */
    public static function write(string $target, array $files): Result
    {
        $reason = '';
        if (!is_dir($target) && !self::attempt(static fn(): bool => mkdir($target, 0o777, true), $reason)) {
            return err(new GenerationFailed("Cannot create {$target}: {$reason}"));
        }

        foreach (glob($target . '/*.php') ?: [] as $old) {
            if (
                !isset($files[$old])
                && str_contains((string) file_get_contents($old), Actions::MARKER)
                && !self::attempt(static fn(): bool => unlink($old), $reason)
            ) {
                return err(new GenerationFailed("Cannot remove {$old}: {$reason}"));
            }
        }

        foreach ($files as $path => $code) {
            if (
                !(is_file($path) && file_get_contents($path) === $code)
                && !self::attempt(static fn(): bool => file_put_contents($path, $code) !== false, $reason)
            ) {
                return err(new GenerationFailed("Cannot write {$path}: {$reason}"));
            }
        }

        return ok(array_keys($files));
    }

    /**
     * Runs a filesystem call with its PHP warning captured instead of printed.
     *
     * @param Closure(): bool $operation
     * @param-out string $reason the warning, or a generic text when there was none
     */
    private static function attempt(Closure $operation, ?string &$reason): bool
    {
        $reason = 'unknown error';
        set_error_handler(static function (int $severity, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
