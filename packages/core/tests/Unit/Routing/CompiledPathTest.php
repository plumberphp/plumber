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

describe('CompiledPath values', function (): void {
    it('decodes the groups, skips the unmatched ones and agrees between the named and positional forms', function (): void {
        $path = PathCompiler::compile('/u/{id}/{tag?}');
        $named = [];
        $positional = [];
        preg_match($path->regex, '/u/a%20b', $named, PREG_UNMATCHED_AS_NULL);
        preg_match("\x01^" . $path->pattern . "$\x01D", '/u/a%20b', $positional, PREG_UNMATCHED_AS_NULL);

        expect($path->namedValues($named))->toBe(['id' => 'a b'])
            ->and($path->positionalValues($positional))->toBe(['id' => 'a b']);
    });
});
