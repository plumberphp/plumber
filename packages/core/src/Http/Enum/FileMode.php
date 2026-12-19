<?php

declare(strict_types=1);

namespace Plumber\Http\Enum;

/**
 * How Stream::fromFile() opens a file: fopen()'s modes, named for what they do to it. Read and ReadWrite need the file
 * to exist, WriteNew and ReadWriteNew need it not to, the others create it when it is missing. No case has `b` or
 * `t`: files open as binary, PHP's default, with no Windows line-ending translation.
 */
enum FileMode: string
{
    /** Read only, from the start. */
    case Read = 'r';

    /** Read and write, from the start, keeping the content. */
    case ReadWrite = 'r+';

    /** Write only: the file is emptied first. */
    case WriteTruncate = 'w';

    /** Read and write: the file is emptied first. */
    case ReadWriteTruncate = 'w+';

    /** Write only, every write at the end. */
    case Append = 'a';

    /** Read, and write at the end. */
    case ReadAppend = 'a+';

    /** Write only, to a file that must not exist yet. */
    case WriteNew = 'x';

    /** Read and write, to a file that must not exist yet. */
    case ReadWriteNew = 'x+';

    /** Write only, from the start, keeping the content. */
    case WriteCreate = 'c';

    /** Read and write, from the start, keeping the content (ReadWrite that creates the file). */
    case ReadWriteCreate = 'c+';
}
