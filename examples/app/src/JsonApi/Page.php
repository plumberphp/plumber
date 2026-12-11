<?php

declare(strict_types=1);

namespace App\JsonApi;

/**
 * One page of a cursor-paginated list: the rows, and the cursor of each adjacent page (null when there is none).
 *
 * @template-covariant T
 */
final readonly class Page
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public array $items,
        public ?int $prevCursor,
        public ?int $nextCursor,
    ) {}
}
