<?php

declare(strict_types=1);

use App\User\Dto\NewUser;
use App\User\Error\InvalidInput;

/**
 * @param array<array-key, mixed> $input
 *
 * @return list<string> the fields NewUser::fromInput rejects
 */
function exampleRejectedFields(array $input): array
{
    $result = NewUser::fromInput($input);
    expect($result->isErr())->toBeTrue();

    $error = $result->unwrapErr();
    expect($error)->toBeInstanceOf(InvalidInput::class);

    return array_keys($error->errors);
}

describe('NewUser', function (): void {
    it('trims the name and the email', function (): void {
        $user = NewUser::fromInput(['name' => '  Ada  ', 'email' => ' ada@example.com '])->expect('A valid user.');

        expect([$user->name, $user->email])->toBe(['Ada', 'ada@example.com']);
    });

    it('takes a name of exactly 100 characters, counting characters and not bytes', function (string $name): void {
        expect(NewUser::fromInput(['name' => $name, 'email' => 'ada@example.com'])->isOk())->toBeTrue();
    })->with([
        'ascii' => [str_repeat('x', 100)],
        'two-byte characters' => [str_repeat('é', 100)],
    ]);

    it('rejects a name that is missing, blank, too long or holds an invisible character', function (mixed $name): void {
        expect(exampleRejectedFields(['name' => $name, 'email' => 'ada@example.com']))->toBe(['name']);
    })->with([
        'missing' => [null],
        'empty' => [''],
        'blank' => ['   '],
        'a number' => [12],
        'a list' => [['Ada']],
        '101 characters' => [str_repeat('x', 101)],
        '101 two-byte characters' => [str_repeat('é', 101)],
        'a control character' => ["Ada\x00Lovelace"],
        'a line break' => ["Ada\nLovelace"],
        'a bidi override' => ["Ada\u{202E}Lovelace"],
        'a zero-width space' => ["Ada\u{200B}Lovelace"],
        'invalid UTF-8' => ["Ada\xC3\x28"],
    ]);

    it('rejects an email that is missing or not an address', function (mixed $email): void {
        expect(exampleRejectedFields(['name' => 'Ada', 'email' => $email]))->toBe(['email']);
    })->with([
        'missing' => [null],
        'empty' => [''],
        'no domain' => ['ada@'],
        'no at sign' => ['ada.example.com'],
        'a number' => [12],
        'a list' => [['ada@example.com']],
    ]);

    it('names every field that is wrong, with a message for each', function (): void {
        $error = NewUser::fromInput([])->unwrapErr();

        expect($error)->toBeInstanceOf(InvalidInput::class);
        expect(array_keys($error->errors))->toBe(['name', 'email']);
        expect($error->errors['name'])->toContain('100 characters');
        expect($error->errors['email'])->toContain('email');
    });
});
