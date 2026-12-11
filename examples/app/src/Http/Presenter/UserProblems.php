<?php

declare(strict_types=1);

namespace App\Http\Presenter;

use App\JsonApi\ApiProblem;
use App\Shared\Error\InvalidInput;
use App\User\Error\EmailTaken;
use App\User\Error\TransitionRefused;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use Dudas\StateMachine\Blocker;
use LogicException;

/**
 * The one place a user's domain errors become HTTP answers. Use it as the unwrapOrElse() of a use case's Result:
 * `->unwrapOrElse(UserProblems::raise(...))`.
 */
final class UserProblems
{
    /**
     * @throws ApiProblem always
     */
    public static function raise(object $error): never
    {
        throw self::from($error);
    }

    public static function from(object $error): ApiProblem
    {
        return match (true) {
            $error instanceof InvalidInput => ApiProblem::invalid($error),
            $error instanceof UserNotFound => new ApiProblem(404, 'Not Found', "User {$error->id} not found."),
            $error instanceof EmailTaken => self::emailTaken($error),
            $error instanceof VersionMismatch => self::stale($error),
            $error instanceof TransitionRefused => self::refused($error),
            default => throw new LogicException('No HTTP answer for ' . $error::class . '.'),
        };
    }

    private static function emailTaken(EmailTaken $e): ApiProblem
    {
        return new ApiProblem(409, 'Conflict', "{$e->email} is already registered.", [
            ['detail' => "{$e->email} is already registered.", 'source' => ['pointer' => '/data/attributes/email']],
        ]);
    }

    private static function stale(VersionMismatch $e): ApiProblem
    {
        return new ApiProblem(
            412,
            'Precondition Failed',
            "User {$e->id} changed since you read it: fetch it again, then retry.",
            headers: ['ETag' => "\"{$e->current}\""],
        );
    }

    private static function refused(TransitionRefused $e): ApiProblem
    {
        if ($e->blockers === []) {
            return new ApiProblem(409, 'Conflict', "A {$e->from->value} user can't {$e->action->value}.");
        }

        return new ApiProblem(
            422,
            'Action refused',
            "The {$e->action->value} was refused.",
            array_map(
                /** @return array{detail: string, code: string, source: array{pointer: string}} */
                static fn(Blocker $b): array => [
                    'detail' => $b->message,
                    'code' => $b->code,
                    'source' => [
                        'pointer' => is_string($b->parameters['pointer'] ?? null) ? $b->parameters['pointer'] : '',
                    ],
                ],
                $e->blockers,
            ),
        );
    }
}
