<?php

declare(strict_types=1);

use NandorDudas\Plumber\Routing\Internal\CompiledPath;
use NandorDudas\Plumber\Routing\Internal\PathCompiler;

describe('CompiledPath::literal', function (): void {
    it('compiles a static path exactly like the full compiler', function (string $path): void {
        expect(CompiledPath::literal($path))->toEqual(PathCompiler::compile($path));
    })->with(['/', '/hello', '/api/v1/users', '/a.b+c*(d)', '/2024/report', '/a~b_c-d']);
});
