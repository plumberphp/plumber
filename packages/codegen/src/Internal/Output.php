<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use NandorDudas\Result\Result;
use Plumber\Codegen\Actions;
use Plumber\Codegen\Error\GenerationFailed;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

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
     * @return list<string>
     */
    public static function write(string $target, array $files): array
    {
        is_dir($target) || mkdir($target, 0o777, true);

        foreach (glob($target . '/*.php') ?: [] as $old) {
            if (!isset($files[$old]) && str_contains((string) file_get_contents($old), Actions::MARKER)) {
                unlink($old);
            }
        }

        foreach ($files as $path => $code) {
            is_file($path) && file_get_contents($path) === $code || file_put_contents($path, $code);
        }

        return array_keys($files);
    }
}
