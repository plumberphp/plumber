<?php

declare(strict_types=1);

use Plumber\Http\ValueObject\Headers;

describe('Headers', function (): void {
    it('starts empty', function (): void {
        expect(Headers::none()->all())->toBe([])
            ->and(Headers::none()->has('X'))->toBeFalse()
            ->and(Headers::none()->get('X'))->toBe([])
            ->and(Headers::none()->line('X'))->toBe('');
    });

    it('looks names up case-insensitively and keeps the original casing', function (): void {
        $h = Headers::from(['Content-Type' => 'text/html']);

        expect($h->has('content-type'))->toBeTrue()
            ->and($h->has('CONTENT-TYPE'))->toBeTrue()
            ->and($h->get('cOnTeNt-TyPe'))->toBe(['text/html'])
            ->and($h->all())->toBe(['Content-Type' => ['text/html']]);
    });

    it('with() replaces values and the name casing', function (): void {
        $a = Headers::from(['X-A' => ['1', '2']]);
        $b = $a->with('x-a', '3');

        expect($b->all())->toBe(['x-a' => ['3']])
            ->and($a->all())->toBe(['X-A' => ['1', '2']]);
    });

    it('withAdded() appends and keeps the first casing, or creates', function (): void {
        $a = Headers::from(['X-A' => '1']);
        $b = $a->withAdded('x-a', ['2', '3'])->withAdded('X-B', '9');

        expect($b->all())->toBe(['X-A' => ['1', '2', '3'], 'X-B' => ['9']])
            ->and($a->all())->toBe(['X-A' => ['1']]);
    });

    it('without() removes regardless of case and leaves the original alone', function (): void {
        $a = Headers::from(['X-A' => '1', 'X-B' => '2']);
        $b = $a->without('x-a');

        expect($b->all())->toBe(['X-B' => ['2']])
            ->and($a->has('X-A'))->toBeTrue()
            ->and($a->without('nope')->all())->toBe($a->all());
    });

    it('withFirst() moves the header to the front and replaces existing', function (): void {
        $h = Headers::from(['A' => '1', 'Host' => 'old', 'B' => '2'])->withFirst('host', 'new');

        expect(array_keys($h->all()))->toBe(['host', 'A', 'B'])
            ->and($h->get('Host'))->toBe(['new']);
    });

    it('line() joins with a comma and space', function (): void {
        expect(Headers::from(['A' => ['x', 'y']])->line('a'))->toBe('x, y');
    });

    it('accepts int values and trims optional whitespace', function (): void {
        $h = Headers::from(['A' => 5, 'B' => " \t v \t", 'C' => [1, ' two ']]);

        expect($h->get('A'))->toBe(['5'])
            ->and($h->get('B'))->toBe(['v'])
            ->and($h->get('C'))->toBe(['1', 'two']);
    });

    it('re-indexes array values', function (): void {
        expect(Headers::from(['A' => [3 => 'x', 7 => 'y']])->get('A'))->toBe(['x', 'y']);
    });

    it('accepts obs-text bytes and tabs inside values', function (): void {
        expect(Headers::from(['A' => "a\tb\xE9"])->get('A'))->toBe(["a\tb\xE9"]);
    });

    it('stores a numeric header name under an int key (documented)', function (): void {
        $h = Headers::from(['123' => 'x']);

        expect($h->has('123'))->toBeTrue()
            ->and($h->get('123'))->toBe(['x'])
            ->and($h->all())->toBe([123 => ['x']])
            ->and(array_key_first($h->all()))->toBeInt();

        $h2 = Headers::none()->with('456', 'y');
        expect($h2->all())->toBe([456 => ['y']]);
    });

    it('rejects values with control characters', function (string $value): void {
        expect(fn() => Headers::none()->with('X', $value))->toThrow(InvalidArgumentException::class, 'invalid characters');
    })->with([
        'CR' => ["a\rb"],
        'LF' => ["a\nb"],
        'CRLF injection' => ["a\r\nInjected: 1"],
        'NUL' => ["a\0b"],
        'DEL' => ["a\x7Fb"],
        'other control' => ["a\x01b"],
    ]);

    it('rejects CR/LF in values via every entry point', function (): void {
        expect(fn() => Headers::from(['X' => "a\r\nb"]))->toThrow(InvalidArgumentException::class)
            ->and(fn() => Headers::none()->withAdded('X', "a\nb"))->toThrow(InvalidArgumentException::class)
            ->and(fn() => Headers::none()->withFirst('X', "a\0b"))->toThrow(InvalidArgumentException::class);
    });

    it('rejects names that are not tokens', function (string $name): void {
        expect(fn() => Headers::none()->with($name, 'v'))->toThrow(InvalidArgumentException::class, 'Invalid header name');
    })->with([
        'empty' => [''],
        'space' => ['A B'],
        'colon' => ['A:B'],
        'CRLF' => ["A\r\nB"],
        'NUL' => ["A\0"],
        'non-ascii' => ["A\xE9"],
        'slash' => ['A/B'],
    ]);

    it('rejects an empty value list', function (): void {
        expect(fn() => Headers::none()->with('X', []))->toThrow(InvalidArgumentException::class, 'at least one value');
    });

    it('rejects non-string values', function (mixed $value): void {
        expect(fn() => Headers::none()->with('X', $value))->toThrow(InvalidArgumentException::class, 'must be strings');
    })->with([
        'null' => [null],
        'float' => [1.5],
        'bool' => [true],
        'object' => [new stdClass()],
        'nested array' => [[['x']]],
    ]);

    it('knows what a token is', function (string $name, bool $expected): void {
        expect(Headers::isToken($name))->toBe($expected);
    })->with([
        ['GET', true],
        ['X-Custom_1.2~', true],
        ["!#$%&'*+.^_`|~", true],
        ['123', true],
        ['', false],
        ['a b', false],
        ['a,b', false],
        ["a\n", false],
        ['a(b)', false],
    ]);
});

describe('Headers::valid()', function (): void {
    it('keeps the valid headers and drops the rest without throwing', function (): void {
        $headers = Headers::valid([
            'Accept' => 'application/json',
            'Bad Name' => 'x',
            '' => 'empty name',
            'X-Newline' => "a\r\nInjected: 1",
            'X-Nul' => "a\0b",
            'X-Empty-List' => [],
            'X-Object' => new stdClass(),
            'X-Tab' => "a\tb",
            'X-High' => "caf\xC3\xA9",
            123 => 'numeric name',
        ]);

        expect($headers->all())->toBe([
            'Accept' => ['application/json'],
            'X-Tab' => ["a\tb"],
            'X-High' => ["caf\xC3\xA9"],
            '123' => ['numeric name'],
        ]);
    });

    it('trims and merges like from()', function (): void {
        $valid = Headers::valid(['Accept' => ' a ', 'accept' => ['b', 'c']]);

        expect($valid->all())->toBe(Headers::from(['Accept' => ' a ', 'accept' => ['b', 'c']])->all())
            ->and($valid->get('ACCEPT'))->toBe(['a', 'b', 'c']);
    });
});

describe('Header name and value checks', function (): void {
    it('accepts exactly the RFC 9110 token characters in a name', function (): void {
        $token = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
        foreach (range(0, 255) as $byte) {
            expect(Headers::isToken(chr($byte)))->toBe(str_contains($token, chr($byte)));
        }

        expect(Headers::isToken(''))->toBeFalse();
    });

    it('accepts a value byte unless it is a control character other than tab', function (): void {
        foreach (range(0, 255) as $byte) {
            $allowed = $byte === 0x09 || $byte >= 0x20 && $byte !== 0x7F;
            $set = static fn(): Headers => Headers::from(['X' => 'a' . chr($byte) . 'b']);

            $allowed
                ? expect($set()->line('X'))->toBe('a' . chr($byte) . 'b')
                : expect($set)->toThrow(InvalidArgumentException::class, 'invalid characters');
        }
    });
});

describe('Headers::isValue()', function (): void {
    it('accepts text and tab and refuses other control characters', function (): void {
        expect(Headers::isValue(''))->toBeTrue()
            ->and(Headers::isValue("a\tb c"))->toBeTrue()
            ->and(Headers::isValue("a\r\nb"))->toBeFalse()
            ->and(Headers::isValue("a\0"))->toBeFalse()
            ->and(Headers::isValue("a\x7F"))->toBeFalse();
    });
});

describe('Headers::fromEntries()', function (): void {
    it('wraps entries a caller has already normalized', function (): void {
        $headers = Headers::fromEntries(['accept' => ['Accept', ['a', 'b']]]);

        expect($headers->all())->toBe(['Accept' => ['a', 'b']])->and($headers->line('ACCEPT'))->toBe('a, b');
    });
});
