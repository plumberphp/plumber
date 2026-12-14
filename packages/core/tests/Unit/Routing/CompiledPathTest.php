<?php

declare(strict_types=1);

use Plumber\Routing\Internal\CompiledPath;
use Plumber\Routing\Internal\PathCompiler;

describe('CompiledPath::literal', function (): void {
    it('compiles a static path exactly like the full compiler', function (string $path): void {
        expect(CompiledPath::literal($path))->toEqual(PathCompiler::compile($path));
    })->with(['/', '/hello', '/api/v1/users', '/a.b+c*(d)', '/2024/report', '/a~b_c-d']);
});

describe('PathCompiler::compile() segments', function (): void {
    it('puts a segment with one placeholder in as text and splits one with two', function (): void {
        $one = PathCompiler::compile('/a/{id}/b');
        $two = PathCompiler::compile('/f/{name}.{ext}');

        expect($one->regex)->toBe("\x01^/a/(?P<id>[^/]+)/b$\x01D")
            ->and($one->pattern)->toBe('/a/([^/]+)/b')
            ->and($one->captures)->toBe([['id', null]])
            ->and($two->captures)->toHaveCount(1)
            ->and($two->captures[0][1])->not->toBeNull()
            ->and($two->positionalValues([1 => '/x.y']))->toBe(['name' => 'x', 'ext' => 'y']);
    });
});
