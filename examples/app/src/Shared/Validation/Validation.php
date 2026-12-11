<?php

declare(strict_types=1);

namespace App\Shared\Validation;

use App\Shared\Error\InvalidInput;
use Plumber\Result\Result;
use Respect\Validation\Validator;
use Respect\Validation\ValidatorBuilder;

use function Plumber\Result\err;
use function Plumber\Result\ok;

/**
 * Respect\Validation wired into Result: Ok with the input when every rule passes, Err(InvalidInput) with one message
 * per failing field otherwise, keyed like the input ("email" => "Email must be an email address").
 *
 * Respect reports every rule that failed; a client wants one line per field, so each field keeps the first message
 * of its own branch. Give each field's rules a name (v::named('Email', ...)) and the message reads as a sentence.
 */
final class Validation
{
    /**
     * @template T
     *
     * @param T $input
     *
     * @return Result<T, InvalidInput>
     */
    #[\NoDiscard]
    public static function check(Validator $rules, mixed $input): Result
    {
        $builder = $rules instanceof ValidatorBuilder ? $rules : ValidatorBuilder::init($rules);
        $result = $builder->validate($input);
        if (!$result->hasFailed()) {
            return ok($input);
        }

        $errors = [];
        foreach (array_keys($result->getMessages()) as $path) {
            $field = $path === '__root__' ? null : $result->findByPath($path);
            if ($field !== null && $field->hasFailed()) {
                $errors[(string) $path] = $field->getMessage();
            }
        }

        // A rule on the input as a whole failed (not an array, say): no field to name.
        return err(new InvalidInput($errors !== [] ? $errors : ['input' => $result->getMessage()]));
    }
}
