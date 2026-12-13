<?php

declare(strict_types=1);

use Plumber\Http\Internal\InputStream;

describe('InputStream', function (): void {
    it('reads php://input through every method once opened', function (): void {
        // php://input is empty and read-only on the CLI.
        $stream = new InputStream();

        expect($stream->isReadable())->toBeTrue()
            ->and($stream->isWritable())->toBeFalse()
            ->and($stream->isSeekable())->toBeTrue()
            ->and($stream->getMetadata('uri'))->toBe('php://input')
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

        try {
            $stream = new InputStream();
            $size = $stream->getSize();
        } finally {
            stream_wrapper_restore('php');
        }

        expect($size)->toBe(0)->and((string) $stream)->toBe('');
    });
});
