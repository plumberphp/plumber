<?php

declare(strict_types=1);

namespace App\Task\Dto;

use App\Task\Error\InvalidTask;
use NandorDudas\Result\Result;

use function NandorDudas\Result\err;
use function NandorDudas\Result\ok;

/**
 * A validated write: the new title and state, and the revision it is based on (0: create).
 */
final readonly class TaskDraft
{
    private function __construct(
        public string $id,
        public string $title,
        public bool $done,
        public int $baseRev,
    ) {}

    /**
     * @param array<array-key, mixed> $input
     *
     * @return Result<self, InvalidTask>
     */
    #[\NoDiscard]
    public static function fromInput(string $id, array $input): Result
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        // @mago-expect analysis:mixed-assignment
        $done = $input['done'] ?? false;
        // @mago-expect analysis:mixed-assignment
        $rev = $input['rev'] ?? 0;

        $errors = array_filter([
            'title' =>
                $title === '' || mb_strlen($title) > 200 || preg_match('/\p{C}/u', $title) !== 0
                    ? 'Required, at most 200 characters, no control or formatting characters.'
                    : null,
            'done' => is_bool($done) ? null : 'Must be true or false.',
            'rev' => is_int($rev) && $rev >= 0 ? null : 'Must be a non-negative integer.',
        ]);

        if ($errors !== [] || !is_bool($done) || !is_int($rev)) {
            /** @var non-empty-array<string, string> $errors a wrong type always sets one */
            return err(new InvalidTask($errors));
        }

        return ok(new self($id, $title, $done, $rev));
    }
}
