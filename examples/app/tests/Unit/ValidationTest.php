<?php

declare(strict_types=1);

use App\Shared\Error\InvalidInput;
use App\Shared\Validation\Validation;
use Respect\Validation\ValidatorBuilder as v;

describe('Validation', function (): void {
    $rules = v::key('age', v::named('Age', v::intType()->between(0, 150)))->key('tags', v::named('Tags', v::arrayType()));

    it('returns the input unchanged when every rule passes', function () use ($rules): void {
        expect(Validation::check($rules, ['age' => 36, 'tags' => []])->unwrap())->toBe(['age' => 36, 'tags' => []]);
    });

    it('keeps one message per failing field, the first of its branch', function () use ($rules): void {
        $error = Validation::check($rules, ['age' => '36'])->unwrapErr();

        expect($error)->toBeInstanceOf(InvalidInput::class)->and($error->errors)->toBe([
            'age' => 'Age must be an integer',
            'tags' => 'Tags must be present',
        ]);
    });

    it('names the input as a whole when no field is to blame', function (): void {
        expect(Validation::check(v::arrayType(), 'nope')->unwrapErr()->errors)->toBe([
            'input' => '"nope" must be an array',
        ]);
    });
});
