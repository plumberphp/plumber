<?php

declare(strict_types=1);

namespace App\User\Dto;

use App\{Shared\Error\InvalidInput, Shared\Validation\Validation};
use Plumber\Result\Result;
use Respect\{Validation\Validator, Validation\ValidatorBuilder as v};

final readonly class NewUser
{
    private function __construct(
        public string $name,
        public string $email,
    ) {}

    // #region validate
    /**
     * Trims, then validates with Respect\Validation (see Validation::check()): one message per wrong field. Fields
     * other than name and email are ignored.
     *
     * @param array<array-key, mixed> $input
     *
     * @return Result<self, InvalidInput>
     */
    #[\NoDiscard]
    public static function fromInput(array $input): Result
    {
        $input = array_map(static fn(mixed $value): mixed => is_string($value) ? trim($value) : $value, $input);

        return Validation::check(self::rules(), $input)->map(
            /** @param array<array-key, mixed> $valid strings: the rules checked them */
            static fn(array $valid): self => new self((string) $valid['name'], (string) $valid['email']),
        );
    }

    private static function rules(): Validator
    {
        return v::key('name', v::named('Name', v::stringType()
            ->lengthBetween(1, 100)
            ->templated(
                // \p{C}: control, format (bidi overrides, zero-width) and unassigned characters; invalid UTF-8 fails too.
                '{{subject}} must not contain control or formatting characters',
                v::regex('/^\P{C}*$/u'),
            )))->key('email', v::named('Email', v::stringType()->email()));
    }

    // #endregion validate
}
