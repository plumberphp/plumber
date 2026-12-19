<?php

declare(strict_types=1);

namespace App\JsonApi;

use Plumber\Routing\Router;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The links object of a cursor-paginated collection: self, first, prev and next, null past either end.
 */
final readonly class CursorLinks
{
    public function __construct(
        private Router $router,
    ) {}

    // #region links
    /**
     * @param Page<mixed> $page
     *
     * @return array{self: string, first: string, prev: ?string, next: ?string}
     */
    public function for(string $route, Request $request, PageQuery $query, Page $page): array
    {
        $size = ['page[size]' => $query->size];

        return [
            'self' => (string) $request->getUri(),
            'first' => $this->router->url($route, $size),
            'prev' => $page->prevCursor === null
                ? null
                : $this->router->url($route, [...$size, 'page[before]' => $page->prevCursor]),
            'next' => $page->nextCursor === null
                ? null
                : $this->router->url($route, [...$size, 'page[after]' => $page->nextCursor]),
        ];
    }

    // #endregion links
}
