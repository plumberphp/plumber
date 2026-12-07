<?php

declare(strict_types=1);

use NandorDudas\Plumber\Http\Internal\UploadedFiles;
use NandorDudas\Plumber\Http\Message\UploadedFile;

describe('UploadedFiles::normalize', function (): void {
    it('returns an empty tree for no files', function (): void {
        expect(UploadedFiles::normalize([]))->toBe([]);
    });

    it('builds an UploadedFile per flat field', function (): void {
        $tree = UploadedFiles::normalize([
            'avatar' => ['tmp_name' => '/tmp/php1', 'size' => 12, 'error' => UPLOAD_ERR_OK, 'name' => 'me.png', 'type' => 'image/png'],
        ]);

        expect($tree)->toHaveKey('avatar')
            ->and($tree['avatar'])->toBeInstanceOf(UploadedFile::class)
            ->and($tree['avatar']->getSize())->toBe(12)
            ->and($tree['avatar']->getError())->toBe(UPLOAD_ERR_OK)
            ->and($tree['avatar']->getClientFilename())->toBe('me.png')
            ->and($tree['avatar']->getClientMediaType())->toBe('image/png');
    });

    it('marks files as SAPI uploads, so forged paths are refused (security)', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'plumber-forged-');
        file_put_contents($path, 'secret');

        try {
            $file = UploadedFiles::normalize(['f' => ['tmp_name' => $path, 'size' => 6, 'error' => 0, 'name' => 'x', 'type' => 't']])['f'];

            expect(fn() => $file->getStream())->toThrow(RuntimeException::class, 'not an uploaded file')
                ->and(fn() => $file->moveTo(sys_get_temp_dir() . '/plumber-forged-target'))
                ->toThrow(RuntimeException::class, 'not an uploaded file')
                ->and(file_exists($path))->toBeTrue();
        } finally {
            unlink($path);
        }
    });

    it('transposes the nested layout PHP uses for name="files[]"', function (): void {
        $tree = UploadedFiles::normalize([
            'files' => [
                'name' => ['a.txt', 'b.txt'],
                'type' => ['text/plain', 'text/csv'],
                'tmp_name' => ['/tmp/1', '/tmp/2'],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_PARTIAL],
                'size' => [1, 2],
            ],
        ]);

        expect($tree['files'])->toHaveCount(2)
            ->and($tree['files'][0])->toBeInstanceOf(UploadedFile::class)
            ->and($tree['files'][0]->getClientFilename())->toBe('a.txt')
            ->and($tree['files'][1]->getClientMediaType())->toBe('text/csv')
            ->and($tree['files'][1]->getError())->toBe(UPLOAD_ERR_PARTIAL)
            ->and($tree['files'][1]->getSize())->toBe(2);
    });

    it('handles deeper named nesting', function (): void {
        $tree = UploadedFiles::normalize([
            'docs' => [
                'name' => ['a' => ['b' => 'x.txt']],
                'type' => ['a' => ['b' => 'text/plain']],
                'tmp_name' => ['a' => ['b' => '/tmp/x']],
                'error' => ['a' => ['b' => 0]],
                'size' => ['a' => ['b' => 5]],
            ],
        ]);

        expect($tree['docs']['a']['b'])->toBeInstanceOf(UploadedFile::class)
            ->and($tree['docs']['a']['b']->getClientFilename())->toBe('x.txt')
            ->and($tree['docs']['a']['b']->getSize())->toBe(5);
    });

    it('tolerates missing sibling lists in nested specs', function (): void {
        $tree = UploadedFiles::normalize(['f' => ['tmp_name' => ['/tmp/1']]]);

        expect($tree['f'][0])->toBeInstanceOf(UploadedFile::class)
            ->and($tree['f'][0]->getError())->toBe(UPLOAD_ERR_NO_FILE)
            ->and($tree['f'][0]->getSize())->toBeNull()
            ->and($tree['f'][0]->getClientFilename())->toBeNull();
    });

    it('drops malformed entries instead of throwing', function (array $files): void {
        expect(UploadedFiles::normalize($files))->toBe([]);
    })->with([
        'scalar spec' => [['f' => 'nope']],
        'null spec' => [['f' => null]],
        'no tmp_name' => [['f' => ['size' => 1]]],
        'int tmp_name' => [['f' => ['tmp_name' => 5]]],
        'null tmp_name' => [['f' => ['tmp_name' => null]]],
    ]);

    it('keeps an empty branch when every nested leaf is malformed', function (array $tmpNames): void {
        expect(UploadedFiles::normalize(['f' => ['tmp_name' => $tmpNames]]))->toBe(['f' => []]);
    })->with(['bad leaves' => [[1, null]], 'empty list' => [[]]]);

    it('keeps good siblings when dropping bad ones', function (): void {
        $tree = UploadedFiles::normalize(['bad' => 'x', 'good' => ['tmp_name' => '/tmp/1', 'error' => 0], 'f' => ['tmp_name' => ['/tmp/a', 7]]]);

        expect(array_keys($tree))->toBe(['good', 'f'])->and(array_keys($tree['f']))->toBe([0]);
    });

    it('coerces odd client data to safe defaults', function (): void {
        $f = UploadedFiles::normalize([
            'f' => ['tmp_name' => '/tmp/1', 'size' => '12', 'error' => '0', 'name' => ['x'], 'type' => 5],
        ])['f'];

        expect($f->getSize())->toBeNull()
            ->and($f->getError())->toBe(UPLOAD_ERR_NO_FILE)
            ->and($f->getClientFilename())->toBeNull()
            ->and($f->getClientMediaType())->toBeNull();
    });

    it('replaces an unknown error code by UPLOAD_ERR_NO_FILE', function (int $code): void {
        $f = UploadedFiles::normalize(['f' => ['tmp_name' => '/tmp/1', 'size' => 3, 'error' => $code, 'name' => 'n', 'type' => 't']])['f'];

        expect($f->getError())->toBe(UPLOAD_ERR_NO_FILE)->and($f->getSize())->toBeNull()->and($f->getClientFilename())->toBeNull();
    })->with([[99], [-1], [5], [9]]);
});
