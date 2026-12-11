<?php

declare(strict_types=1);

namespace App\JsonApi;

use App\Shared\Error\InvalidInput;
use App\Shared\Validation\Validation;
use Respect\Validation\ValidatorBuilder as v;

/**
 * Cursor pagination, as JSON:API's cursor pagination profile spells it: ?page[size]=20&page[after]=40 for the next
 * page, page[before] for the previous one. A cursor is the id of the row next to the page, so a row added or removed
 * meanwhile never shifts the pages the way an offset does.
 */
final readonly class PageQuery
{
    public const int DEFAULT_SIZE = 20;

    public const int MAX_SIZE = 100;

    /**
     * @param positive-int $size
     */
    private function __construct(
        public int $size,
        public ?int $after,
        public ?int $before,
    ) {}

    /**
     * @param array<array-key, mixed> $query the request's query parameters
     *
     * @throws ApiProblem 400 naming the parameter that is wrong
     */
    public static function fromQuery(array $query): self
    {
        if (!is_array($query['page'] ?? [])) {
            throw ApiProblem::parameter('page', 'page must hold page[size], page[after] or page[before].');
        }

        /** @var array<array-key, mixed> $page */
        $page = $query['page'] ?? [];
        $rules = v::keyOptional('size', v::named('page[size]', v::intVal()->between(1, self::MAX_SIZE)))
            ->keyOptional('after', v::named('page[after]', v::intVal()->greaterThanOrEqual(0)))
            ->keyOptional('before', v::named('page[before]', v::intVal()->positive()));

        $valid = Validation::check($rules, $page)->unwrapOrElse(static function (InvalidInput $e): never {
            $field = array_key_first($e->errors);

            throw ApiProblem::parameter("page[{$field}]", $e->errors[$field]);
        });

        if (array_key_exists('after', $valid) && array_key_exists('before', $valid)) {
            throw ApiProblem::parameter('page[before]', 'Send page[after] or page[before], not both.');
        }

        /** @var positive-int $size */
        $size = (int) ($valid['size'] ?? self::DEFAULT_SIZE);

        return new self(
            $size,
            array_key_exists('after', $valid) ? (int) $valid['after'] : null,
            array_key_exists('before', $valid) ? (int) $valid['before'] : null,
        );
    }
}
