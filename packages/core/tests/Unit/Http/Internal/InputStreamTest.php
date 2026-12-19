<?php

declare(strict_types=1);

use Plumber\Http\Enum\PhpStream;
use Plumber\Http\Internal\InputStream;
use Plumber\Tests\Support\FakePhpInput;

describe('InputStream', function (): void {
    it('reads php://input through every method once opened', function (): void {
        // php://input is empty and read-only on the CLI.
        $stream = new InputStream();

        expect($stream->isReadable())->toBeTrue()
            ->and($stream->isWritable())->toBeFalse()
            ->and($stream->isSeekable())->toBeTrue()
            ->and($stream->getMetadata('uri'))->toBe(PhpStream::Input->value)
            ->and($stream->tell())->toBe(0)
            ->and($stream->read(10))->toBe('')
            ->and($stream->eof())->toBeTrue()
            ->and($stream->getContents())->toBe('')
            ->and((string) $stream)->toBe('')
            ->and(fn() => $stream->write('x'))->toThrow(RuntimeException::class, 'not writable');

        $stream->seek(0);
        $stream->rewind();
        $stream->getSize();
        $resource = $stream->detach();

        expect(is_resource($resource))->toBeTrue()->and($stream->detach())->toBeNull();
        fclose($resource);

        $stream->close();
    });

    it('is an empty body when php://input cannot be opened', function (): void {
        stream_wrapper_unregister('php');
        set_error_handler(static fn(): bool => true); // the warning fopen() gives for the missing wrapper

        try {
            $stream = new InputStream();
            $size = $stream->getSize();
        } finally {
            restore_error_handler();
            stream_wrapper_restore('php');
        }

        expect($size)->toBe(0)->and((string) $stream)->toBe('');
    });

    describe('readUpTo', function (): void {
        it('reads the body in one read, up to the length, without opening it twice', function (): void {
            FakePhpInput::serve(str_repeat('x', 100_000), function (): void {
                $stream = new InputStream();

                expect($stream->readUpTo(100_001))->toBe(str_repeat('x', 100_000))
                    ->and(FakePhpInput::$opens)->toBe(1);
            });
        });

        it('keeps a body of \"0\"', function (): void {
            FakePhpInput::serve('0', function (): void {
                $stream = new InputStream();

                expect($stream->readUpTo(10))->toBe('0')->and($stream->getContents())->toBe('0');
            });
        });

        it('stops at the length', function (): void {
            FakePhpInput::serve('0123456789', function (): void {
                expect(new InputStream()->readUpTo(4))->toBe('0123');
            });
        });

        it('leaves the body readable from its start for whatever reads it next', function (): void {
            FakePhpInput::serve('{"a":1}', function (): void {
                $stream = new InputStream();
                $stream->readUpTo(100);

                expect($stream->getContents())->toBe('{"a":1}')
                    ->and(FakePhpInput::$opens)->toBe(1);
            });
        });

        it('reads from the start when asked again', function (): void {
            FakePhpInput::serve('abc', function (): void {
                $stream = new InputStream();

                expect($stream->readUpTo(10))->toBe('abc')->and($stream->readUpTo(10))->toBe('abc');
            });
        });

        it('hands over to the stream once the stream was used', function (): void {
            FakePhpInput::serve('abc', function (): void {
                $stream = new InputStream();
                $stream->tell();

                expect($stream->readUpTo(10))->toBeNull()->and($stream->getContents())->toBe('abc');
            });
        });

        it('is an empty body when php://input cannot be opened', function (): void {
            stream_wrapper_unregister('php');
            set_error_handler(static fn(): bool => true);

            try {
                $stream = new InputStream();
                $json = $stream->readUpTo(10);
            } finally {
                restore_error_handler();
                stream_wrapper_restore('php');
            }

            expect($json)->toBe('')->and((string) $stream)->toBe('');
        });

        it('does not open php://input until it is read', function (): void {
            FakePhpInput::serve('abc', function (): void {
                new InputStream();

                expect(FakePhpInput::$opens)->toBe(0);
            });
        });
    });
});
