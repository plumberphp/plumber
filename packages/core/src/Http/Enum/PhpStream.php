<?php

declare(strict_types=1);

namespace Plumber\Http\Enum;

/**
 * PHP's own I/O streams, the php:// ones opened by name alone: pass `->value` to fopen() or Stream::fromFile(). PHP
 * has no constants for them; for the CLI's standard streams it has the STDIN, STDOUT and STDERR resources.
 */
enum PhpStream: string
{
    /** The request body, read-only. Empty on the CLI. */
    case Input = 'php://input';

    /** Write-only: what is written goes where echo goes. */
    case Output = 'php://output';

    /** In memory up to 2 MiB, then in a temporary file. */
    case Temp = 'php://temp';

    /** In memory, however large. */
    case Memory = 'php://memory';
}
