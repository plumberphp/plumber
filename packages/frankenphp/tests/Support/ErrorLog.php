<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\FrankenPhp\Tests\Support;

use Closure;

/** Captures what error_log() writes while $work runs, by pointing the error_log ini at a temp file. */
final class ErrorLog
{
    public static function capture(Closure $work): string
    {
        $file = tempnam(sys_get_temp_dir(), 'plumber-log');
        $previous = ini_set('error_log', $file);

        try {
            $work();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        $contents = (string) file_get_contents($file);
        unlink($file);

        return $contents;
    }
}
