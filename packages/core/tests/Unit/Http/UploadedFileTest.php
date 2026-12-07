<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Message\Stream;
use NandorDudas\Plumber\Http\Message\UploadedFile;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

beforeEach(function (): void {
    $this->files = [];
    $this->dirs = [];
    $this->tmp = function (string $content = ''): string {
        $path = tempnam(sys_get_temp_dir(), 'plumber-upload-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    };
    $this->target = function (): string {
        $path = sys_get_temp_dir() . '/plumber-target-' . bin2hex(random_bytes(6));
        $this->files[] = $path;

        return $path;
    };
});

afterEach(function (): void {
    foreach ($this->files as $file) {
        file_exists($file) && unlink($file);
    }
    foreach ($this->dirs as $dir) {
        is_dir($dir) && rmdir($dir);
    }
});

describe('UploadedFile metadata', function (): void {
    it('exposes size, error and client data', function (): void {
        $f = new UploadedFile(Stream::fromString('x'), 1, UPLOAD_ERR_OK, 'a.txt', 'text/plain');

        expect($f)->toBeInstanceOf(UploadedFileInterface::class)
            ->and($f->getSize())->toBe(1)
            ->and($f->getError())->toBe(UPLOAD_ERR_OK)
            ->and($f->getClientFilename())->toBe('a.txt')
            ->and($f->getClientMediaType())->toBe('text/plain');
    });

    it('defaults optional data to null', function (): void {
        $f = new UploadedFile(Stream::fromString());

        expect($f->getSize())->toBeNull()
            ->and($f->getError())->toBe(UPLOAD_ERR_OK)
            ->and($f->getClientFilename())->toBeNull()
            ->and($f->getClientMediaType())->toBeNull();
    });

    it('accepts every PHP upload error code', function (int $code): void {
        expect((new UploadedFile('/x', error: $code))->getError())->toBe($code);
    })->with([
        UPLOAD_ERR_OK,
        UPLOAD_ERR_INI_SIZE,
        UPLOAD_ERR_FORM_SIZE,
        UPLOAD_ERR_PARTIAL,
        UPLOAD_ERR_NO_FILE,
        UPLOAD_ERR_NO_TMP_DIR,
        UPLOAD_ERR_CANT_WRITE,
        UPLOAD_ERR_EXTENSION,
    ]);

    it('rejects unknown error codes', function (int $code): void {
        expect(fn() => new UploadedFile('/x', error: $code))
            ->toThrow(InvalidArgumentException::class, 'Invalid upload error code');
    })->with([[5], [9], [-1], [99]]);
});

describe('UploadedFile with an upload error', function (): void {
    it('refuses getStream and moveTo', function (): void {
        $f = new UploadedFile(Stream::fromString('x'), error: UPLOAD_ERR_PARTIAL);

        expect(fn() => $f->getStream())->toThrow(RuntimeException::class, 'error code 3')
            ->and(fn() => $f->moveTo(sys_get_temp_dir() . '/x'))->toThrow(RuntimeException::class, 'error code 3');
    });
});

describe('UploadedFile from a stream', function (): void {
    it('returns the very same stream', function (): void {
        $s = Stream::fromString('abc');

        expect((new UploadedFile($s))->getStream())->toBe($s)->toBeInstanceOf(StreamInterface::class);
    });

    it('copies the stream on moveTo, rewinding first, and leaves the stream open', function (): void {
        $s = Stream::fromString('hello world');
        $s->getContents();
        $target = ($this->target)();

        (new UploadedFile($s))->moveTo($target);

        expect(file_get_contents($target))->toBe('hello world')
            ->and($s->isReadable())->toBeTrue()
            ->and((string) $s)->toBe('hello world');
    });

    it('copies a large stream in chunks', function (): void {
        $data = str_repeat('0123456789', 5000);
        $target = ($this->target)();

        (new UploadedFile(Stream::fromString($data)))->moveTo($target);

        expect(file_get_contents($target))->toBe($data);
    });

    it('copies a non-seekable stream from where it is', function (): void {
        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writer = new Stream($a);
        $writer->write('socket data');
        $writer->close();
        $target = ($this->target)();

        (new UploadedFile(new Stream($b)))->moveTo($target);

        expect(file_get_contents($target))->toBe('socket data');
    });

    it('copies an empty stream', function (): void {
        $target = ($this->target)();

        (new UploadedFile(Stream::fromString()))->moveTo($target);

        expect(file_get_contents($target))->toBe('');
    });

    it('can be moved only once', function (): void {
        $f = new UploadedFile(Stream::fromString('x'));
        $f->moveTo(($this->target)());

        expect(fn() => $f->moveTo(($this->target)()))->toThrow(RuntimeException::class, 'already moved')
            ->and(fn() => $f->getStream())->toThrow(RuntimeException::class, 'already moved');
    });

    it('does not mark the file moved after a failed move', function (): void {
        $f = new UploadedFile(Stream::fromString('x'));

        expect(fn() => $f->moveTo('/nonexistent-dir-' . bin2hex(random_bytes(4)) . '/f'))->toThrow(RuntimeException::class);

        $f->moveTo(($this->target)());
        expect(true)->toBeTrue();
    });
});

describe('UploadedFile moveTo validation', function (): void {
    it('rejects an empty target path', function (): void {
        expect(fn() => (new UploadedFile(Stream::fromString()))->moveTo(''))
            ->toThrow(InvalidArgumentException::class, 'cannot be empty');
    });

    it('rejects a missing target directory', function (): void {
        $dir = sys_get_temp_dir() . '/plumber-nodir-' . bin2hex(random_bytes(4));

        expect(fn() => (new UploadedFile(Stream::fromString()))->moveTo($dir . '/f'))
            ->toThrow(RuntimeException::class, 'not writable');
    });

    it('rejects a non-writable target directory', function (): void {
        $dir = sys_get_temp_dir() . '/plumber-ro-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o500);
        $this->dirs[] = $dir;

        if (is_writable($dir)) {
            test()->markTestSkipped('Running with privileges that ignore directory permissions.');
        }

        expect(fn() => (new UploadedFile(Stream::fromString()))->moveTo($dir . '/f'))
            ->toThrow(RuntimeException::class, 'not writable');
        chmod($dir, 0o700);
    });
});

describe('UploadedFile from a plain path (not SAPI)', function (): void {
    it('getStream opens the file', function (): void {
        $path = ($this->tmp)('file body');
        $stream = (new UploadedFile($path))->getStream();

        expect($stream)->toBeInstanceOf(StreamInterface::class)
            ->and((string) $stream)->toBe('file body');
    });

    it('getStream on a missing file throws', function (): void {
        $f = new UploadedFile(sys_get_temp_dir() . '/plumber-gone-' . bin2hex(random_bytes(4)));

        expect(fn() => $f->getStream())->toThrow(RuntimeException::class, 'Cannot open');
    });

    it('moveTo renames the file', function (): void {
        $path = ($this->tmp)('move me');
        $target = ($this->target)();

        (new UploadedFile($path, 7))->moveTo($target);

        expect(file_exists($path))->toBeFalse()->and(file_get_contents($target))->toBe('move me');
    });

    it('moveTo throws when the rename fails', function (): void {
        $f = new UploadedFile(sys_get_temp_dir() . '/plumber-gone-' . bin2hex(random_bytes(4)));
        $target = ($this->target)();

        // rename() warns on a missing source; PHPUnit would turn that into an error, so silence it here.
        $thrown = null;
        set_error_handler(static fn(): bool => true);

        try {
            $f->moveTo($target);
        } catch (RuntimeException $e) {
            $thrown = $e;
        } finally {
            restore_error_handler();
        }

        expect($thrown)->toBeInstanceOf(RuntimeException::class)->and($thrown->getMessage())->toContain('Cannot move');
    });

    it('can be moved only once', function (): void {
        $f = new UploadedFile(($this->tmp)('x'));
        $f->moveTo(($this->target)());

        expect(fn() => $f->moveTo(($this->target)()))->toThrow(RuntimeException::class, 'already moved');
    });
});

describe('UploadedFile from the SAPI', function (): void {
    it('getStream refuses a path that is not an uploaded file (regression)', function (): void {
        $path = ($this->tmp)('secret');
        $f = new UploadedFile($path, 6, UPLOAD_ERR_OK, 'x', 'text/plain', fromSapi: true);

        expect(fn() => $f->getStream())->toThrow(RuntimeException::class, 'is not an uploaded file');
    });

    it('moveTo refuses a path that is not an uploaded file and leaves it in place', function (): void {
        $path = ($this->tmp)('secret');
        $target = ($this->target)();
        $f = new UploadedFile($path, fromSapi: true);

        expect(fn() => $f->moveTo($target))->toThrow(RuntimeException::class, 'is not an uploaded file')
            ->and(file_exists($path))->toBeTrue()
            ->and(file_exists($target))->toBeFalse();
    });

    it('a stream source ignores fromSapi', function (): void {
        $s = Stream::fromString('abc');
        $f = new UploadedFile($s, fromSapi: true);
        $target = ($this->target)();

        expect($f->getStream())->toBe($s);
        $f->moveTo($target);
        expect(file_get_contents($target))->toBe('abc');
    });

    it('still reports upload errors before the SAPI check', function (): void {
        $f = new UploadedFile('/x', error: UPLOAD_ERR_NO_FILE, fromSapi: true);

        expect(fn() => $f->getStream())->toThrow(RuntimeException::class, 'error code 4');
    });
});
