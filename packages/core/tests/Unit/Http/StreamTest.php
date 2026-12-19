<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Http\Message\Stream;
use Plumber\Tests\Support\FailingStreamWrapper;
use Psr\Http\Message\StreamInterface;

beforeEach(function (): void {
    $this->files = [];
    $this->tmp = function (string $content = ''): string {
        $path = tempnam(sys_get_temp_dir(), 'plumber-stream-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    };
});

afterEach(function (): void {
    foreach ($this->files as $file) {
        file_exists($file) && unlink($file);
    }
});

describe('Stream construction', function (): void {
    it('implements PSR-7', function (): void {
        expect(Stream::fromString())->toBeInstanceOf(StreamInterface::class);
    });

    it('rejects non-stream resources', function (mixed $value): void {
        expect(fn() => new Stream($value))->toThrow(InvalidArgumentException::class, 'open stream resource');
    })->with([
        'string' => ['nope'],
        'null' => [null],
        'context' => [fn() => stream_context_create()],
    ]);

    it('rejects a closed resource', function (): void {
        $r = fopen(PhpStream::Memory->value, FileMode::ReadWrite->value);
        fclose($r);

        expect(fn() => new Stream($r))->toThrow(InvalidArgumentException::class);
    });

    it('closes and is destroyed quietly once its resource was closed elsewhere', function (): void {
        $closed = fopen(PhpStream::Memory->value, FileMode::ReadWrite->value);
        $destroyed = fopen(PhpStream::Memory->value, FileMode::ReadWrite->value);
        $stream = new Stream($closed);
        $other = new Stream($destroyed);
        fclose($closed);
        fclose($destroyed);

        $stream->close();
        unset($other); // the destructor closes it again

        expect($stream->getSize())->toBeNull();
    });

    it('creates from a string positioned at the start', function (): void {
        $s = Stream::fromString('hello');

        expect($s->tell())->toBe(0)
            ->and($s->getSize())->toBe(5)
            ->and($s->getContents())->toBe('hello')
            ->and((string) $s)->toBe('hello')
            ->and($s->isReadable())->toBeTrue()
            ->and($s->isWritable())->toBeTrue()
            ->and($s->isSeekable())->toBeTrue();
    });

    it('creates an empty stream', function (): void {
        $s = Stream::fromString();

        expect($s->getSize())->toBe(0)->and($s->eof())->toBeTrue()->and((string) $s)->toBe('');
    });

    it('opens files for reading by default', function (): void {
        $path = ($this->tmp)('abc');
        $s = Stream::fromFile($path);

        expect($s->read(0))->toBe('')->and($s->getContents())->toBe('abc')->and($s->getMetadata('uri'))->toBe($path)
            ->and($s->isWritable())->toBeFalse();
    });

    it('refuses to create a file that exists with WriteNew', function (): void {
        $path = ($this->tmp)('abc');

        expect(fn() => Stream::fromFile($path, FileMode::WriteNew))
            ->toThrow(RuntimeException::class, 'with mode "x"');
    });

    it('throws a RuntimeException when the file cannot be opened', function (): void {
        $missing = sys_get_temp_dir() . '/plumber-missing-' . bin2hex(random_bytes(4)) . '/x';

        expect(fn() => Stream::fromFile($missing))->toThrow(RuntimeException::class, 'Cannot open');
    });
});

describe('Stream modes', function (): void {
    it('derives readable/writable from the mode', function (FileMode $mode, bool $r, bool $w): void {
        $path = ($this->tmp)('data');
        $s = Stream::fromFile($path, $mode);

        expect($s->isReadable())->toBe($r)->and($s->isWritable())->toBe($w)->and($s->isSeekable())->toBeTrue();
    })->with([
        [FileMode::Read, true, false],
        [FileMode::ReadWrite, true, true],
        [FileMode::WriteTruncate, false, true],
        [FileMode::ReadWriteTruncate, true, true],
        [FileMode::Append, false, true],
        [FileMode::ReadAppend, true, true],
        [FileMode::WriteCreate, false, true],
        [FileMode::ReadWriteCreate, true, true],
    ]);

    it('opens a file that does not exist yet with WriteNew and ReadWriteNew', function (
        FileMode $mode,
        bool $r,
    ): void {
        $path = ($this->tmp)();
        unlink($path);
        $s = Stream::fromFile($path, $mode);

        expect($s->isReadable())->toBe($r)->and($s->isWritable())->toBeTrue()->and(is_file($path))->toBeTrue();
    })->with([
        [FileMode::WriteNew, false],
        [FileMode::ReadWriteNew, true],
    ]);

    it('refuses to write to a read-only stream', function (): void {
        $s = Stream::fromFile(($this->tmp)('x'), FileMode::Read);

        expect(fn() => $s->write('y'))->toThrow(RuntimeException::class, 'not writable');
    });

    it('refuses to read from a write-only stream', function (): void {
        $s = Stream::fromFile(($this->tmp)('x'), FileMode::WriteTruncate);

        expect(fn() => $s->read(1))->toThrow(RuntimeException::class, 'not readable')
            ->and(fn() => $s->getContents())->toThrow(RuntimeException::class, 'not readable')
            ->and((string) $s)->toBe('');
    });

    it('write returns the byte count and grows the size', function (): void {
        $s = Stream::fromString();

        expect($s->write('abc'))->toBe(3)->and($s->write('de'))->toBe(2)
            ->and($s->getSize())->toBe(5)->and($s->tell())->toBe(5)->and($s->eof())->toBeTrue();
    });

    it('persists written data to a file', function (): void {
        $path = ($this->tmp)();
        $s = Stream::fromFile($path, FileMode::WriteTruncate);
        $s->write('persisted');
        $s->close();

        expect(file_get_contents($path))->toBe('persisted');
    });
});

describe('Stream reading and seeking', function (): void {
    it('reads chunks, zero bytes, and reaches eof', function (): void {
        $s = Stream::fromString('abcdef');

        expect($s->read(0))->toBe('')
            ->and($s->read(2))->toBe('ab')
            ->and($s->tell())->toBe(2)
            ->and($s->eof())->toBeFalse()
            ->and($s->read(100))->toBe('cdef')
            ->and($s->read(1))->toBe('')
            ->and($s->eof())->toBeTrue();
    });

    it('rejects a negative read length', function (): void {
        expect(fn() => Stream::fromString('a')->read(-1))->toThrow(RuntimeException::class, 'negative');
    });

    it('getContents returns the remainder from the current position', function (): void {
        $s = Stream::fromString('abcdef');
        $s->seek(2);

        expect($s->getContents())->toBe('cdef')->and($s->getContents())->toBe('');
    });

    it('__toString rewinds first', function (): void {
        $s = Stream::fromString('abc');
        $s->seek(2);

        expect((string) $s)->toBe('abc');
    });

    it('seeks with every whence and rewinds', function (): void {
        $s = Stream::fromString('0123456789');

        $s->seek(3);
        expect($s->tell())->toBe(3);
        $s->seek(2, SEEK_CUR);
        expect($s->tell())->toBe(5);
        $s->seek(-1, SEEK_END);
        expect($s->tell())->toBe(9)->and($s->read(1))->toBe('9');
        $s->rewind();
        expect($s->tell())->toBe(0)->and($s->eof())->toBeFalse();
    });

    it('throws when a seek fails', function (): void {
        $s = Stream::fromString('abc');

        expect(fn() => $s->seek(-5))->toThrow(RuntimeException::class, 'Cannot seek')
            ->and(fn() => $s->seek(-5, SEEK_END))->toThrow(RuntimeException::class);
    });

    it('works on non-seekable streams', function (): void {
        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writer = new Stream($a);
        $reader = new Stream($b);

        expect($reader->isSeekable())->toBeFalse()
            ->and($writer->write('ping'))->toBe(4);
        expect(fn() => $reader->seek(0))->toThrow(RuntimeException::class, 'not seekable')
            ->and(fn() => $reader->rewind())->toThrow(RuntimeException::class, 'not seekable');

        $writer->close();
        expect((string) $reader)->toBe('ping');
    });

    it('reports a detached stream when seeking', function (): void {
        $s = Stream::fromString('a');
        $s->detach();

        expect(fn() => $s->seek(0))->toThrow(RuntimeException::class, 'detached');
    });
});

describe('Stream metadata and size', function (): void {
    it('returns the whole metadata array or one key', function (): void {
        $s = Stream::fromString('a');

        expect($s->getMetadata())->toBeArray()->toHaveKey('mode')
            ->and($s->getMetadata('seekable'))->toBeTrue()
            ->and($s->getMetadata('mode'))->toBeString()
            ->and($s->getMetadata('nope'))->toBeNull();
    });

    it('getSize reflects the underlying stream', function (): void {
        $s = Stream::fromFile(($this->tmp)('12345'));

        expect($s->getSize())->toBe(5);
    });
});

describe('Stream detach and close', function (): void {
    it('detach returns the resource and disables the stream', function (): void {
        $s = Stream::fromString('abc');
        $r = $s->detach();

        expect(is_resource($r))->toBeTrue()
            ->and($s->detach())->toBeNull()
            ->and($s->getSize())->toBeNull()
            ->and($s->eof())->toBeTrue()
            ->and($s->isReadable())->toBeFalse()
            ->and($s->isWritable())->toBeFalse()
            ->and($s->isSeekable())->toBeFalse()
            ->and($s->getMetadata())->toBe([])
            ->and($s->getMetadata('mode'))->toBeNull()
            ->and((string) $s)->toBe('')
            ->and(fn() => $s->tell())->toThrow(RuntimeException::class, 'detached')
            ->and(fn() => $s->read(1))->toThrow(RuntimeException::class, 'detached')
            ->and(fn() => $s->write('x'))->toThrow(RuntimeException::class, 'detached')
            ->and(fn() => $s->getContents())->toThrow(RuntimeException::class, 'detached');

        expect(stream_get_contents($r, offset: 0))->toBe('abc');
        fclose($r);
    });

    it('close closes the resource and is idempotent', function (): void {
        $s = Stream::fromString('abc');
        $meta = $s->getMetadata();
        $s->close();
        $s->close();

        expect($s->getSize())->toBeNull()
            ->and($s->eof())->toBeTrue()
            ->and(fn() => $s->read(1))->toThrow(RuntimeException::class)
            ->and($meta)->toBeArray();
    });

    it('closes the resource on destruction', function (): void {
        $s = Stream::fromString('abc');
        $r = $s->detach();
        $again = new Stream($r);
        unset($again);

        expect(is_resource($r))->toBeFalse();
    });
});

describe('An empty stream before its first use', function (): void {
    it('is independent of every other empty stream', function (): void {
        $a = Stream::fromString();
        $b = Stream::fromString();
        $a->write('only a');

        expect((string) $a)->toBe('only a')
            ->and((string) $b)->toBe('')
            ->and($b->getSize())->toBe(0);
    });

    it('is readable, writable and seekable, and keeps what is written', function (): void {
        $s = Stream::fromString();

        expect($s->isReadable())->toBeTrue()
            ->and($s->isWritable())->toBeTrue()
            ->and($s->isSeekable())->toBeTrue()
            ->and($s->tell())->toBe(0)
            ->and($s->read(10))->toBe('')
            ->and($s->getContents())->toBe('')
            ->and($s->write('abc'))->toBe(3)
            ->and($s->getSize())->toBe(3);

        $s->rewind();

        expect($s->getContents())->toBe('abc');
    });

    it('reports php://temp metadata', function (): void {
        expect(Stream::fromString()->getMetadata('uri'))->toBe(PhpStream::Temp->value);
    });

    it('hands out an open resource when detached', function (): void {
        $s = Stream::fromString();
        $resource = $s->detach();

        expect(is_resource($resource))->toBeTrue()
            ->and($s->isReadable())->toBeFalse()
            ->and(fn() => $s->write('x'))->toThrow(RuntimeException::class, 'detached');

        fclose($resource);
    });

    it('is unusable once closed', function (): void {
        $s = Stream::fromString();
        $s->close();

        expect($s->isReadable())->toBeFalse()
            ->and($s->isWritable())->toBeFalse()
            ->and($s->getSize())->toBeNull()
            ->and($s->detach())->toBeNull()
            ->and(fn() => $s->write('x'))->toThrow(RuntimeException::class, 'detached');
    });

    it('rejects a negative read like any other stream', function (): void {
        expect(fn() => Stream::fromString()->read(-1))->toThrow(RuntimeException::class, 'negative');
    });
});

describe('A string stream', function (): void {
    it('overwrites in place from the current position, like php://temp', function (): void {
        $s = Stream::fromString('abcdef');
        $s->seek(2);

        expect($s->write('XY'))->toBe(2)
            ->and($s->tell())->toBe(4)
            ->and($s->getContents())->toBe('ef')
            ->and((string) $s)->toBe('abXYef');

        $s->seek(5);
        $s->write('123');

        expect((string) $s)->toBe('abXYe123')->and($s->getSize())->toBe(8);
    });

    it('hands a seek past its end or an unknown whence to php://temp', function (): void {
        $s = Stream::fromString('abc');
        $s->seek(5);
        $s->write('Z');

        expect($s->getMetadata('uri'))->toBe(PhpStream::Temp->value)
            ->and((string) $s)->toBe("abc\0\0Z")
            ->and(fn() => Stream::fromString('abc')->seek(0, 99))->toThrow(RuntimeException::class, 'Cannot seek');
    });

    it('moves to php://temp when written past 2 MiB, and keeps its content and position', function (): void {
        $s = Stream::fromString(str_repeat('a', 2 * 1_024 * 1_024));
        $s->seek(0, SEEK_END);

        expect($s->write('b'))->toBe(1)->and($s->getMetadata('uri'))->toBe(PhpStream::Temp->value);

        $s->seek(-2, SEEK_END);
        expect($s->getContents())->toBe('ab');
    });

    it('detaches into a resource at the same position', function (): void {
        $s = Stream::fromString('abcdef');
        $s->read(4);
        $resource = $s->detach();

        expect(stream_get_contents($resource))->toBe('ef');
        fclose($resource);
    });

    it('is at its end once read or written to it', function (): void {
        $s = Stream::fromString('abc');

        expect($s->eof())->toBeFalse()
            ->and($s->read(3))->toBe('abc')
            ->and($s->eof())->toBeTrue();
    });
});

describe('Stream on a resource that fails', function (): void {
    it('throws a RuntimeException when a write or a read fails', function (): void {
        $stream = new Stream(FailingStreamWrapper::open());

        expect(static fn() => $stream->write('x'))->toThrow(RuntimeException::class, 'Cannot write to the stream.')
            ->and(static fn() => $stream->read(10))->toThrow(RuntimeException::class, 'Cannot read from the stream.');
    });

    it('has no size when fstat() fails', function (): void {
        expect(new Stream(FailingStreamWrapper::open())->getSize())->toBeNull();
    });
});
