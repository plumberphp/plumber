<?php

declare(strict_types=1);

namespace App\User\Dto;

use App\User\Error\InvalidInput;
use NandorDudas\Result\Result;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

final readonly class NewUser
{
    private function __construct(
        public string $name,
        public string $email,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Result<self, InvalidInput>
     */
    #[\NoDiscard]
    public static function fromInput(array $input): Result
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $email = is_string($input['email'] ?? null) ? filter_var(trim($input['email']), FILTER_VALIDATE_EMAIL) : false;

        $errors = array_filter([
            // \p{C}: control, format (bidi overrides, zero-width) and unassigned characters; false is invalid UTF-8.
            'name' =>
                $name === '' || mb_strlen($name) > 100 || preg_match('/\p{C}/u', $name) !== 0
                    ? 'Required, at most 100 characters, no control or formatting characters.'
                    : null,
            'email' => $email === false ? 'A valid email address is required.' : null,
        ]);

        if ($errors !== [] || $email === false) {
            /** @var non-empty-array<string, string> $errors an invalid email always sets one */
            return err(new InvalidInput($errors));
        }

        return ok(new self($name, $email));
    }
}
