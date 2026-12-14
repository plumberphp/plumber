<?php

declare(strict_types=1);

use Plumber\Http\Internal\UriSyntax;
use Plumber\Routing\Internal\PathSyntax;

describe('PathSyntax::PLAIN', function (): void {
    it('is exactly the bytes UriSyntax::PATH accepts, bar "%"', function (): void {
        $plain = [];
        for ($byte = 0; $byte < 256; ++$byte) {
            $char = chr($byte);
            if ($char !== '%' && preg_match(UriSyntax::PATH, $char) !== 1) {
                $plain[] = $char;
            }
        }

        $listed = str_split(PathSyntax::PLAIN);
        sort($plain);
        sort($listed);

        expect($listed)->toBe($plain);
    });

    it('still rejects what the fast path lets through to the regex', function (string $text): void {
        expect(static fn() => PathSyntax::assertLiteral($text, $text))->toThrow(InvalidArgumentException::class);
    })->with(['space' => '/a b', 'stray percent' => '/a%zz', 'brace' => '/a{', 'multibyte' => '/é']);
});
