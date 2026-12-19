<?php

declare(strict_types=1);

namespace App\User\UseCase;

use App\{JsonApi\Page, JsonApi\PageQuery, User\Contract\UserRepositoryInterface as UserRepository, User\Entity\User};

/**
 * One page of users. Asks the repository for one row more than the page: the extra row says whether another page lies
 * further in the direction of travel, without a COUNT(*). The other direction has one whenever the client came through
 * a cursor.
 */
final readonly class ListUsers
{
    public function __construct(
        private UserRepository $users,
    ) {}

    // #region page
    /**
     * @return Page<User>
     */
    public function __invoke(PageQuery $query): Page
    {
        if ($query->before !== null) {
            $users = $this->users->pageBefore($query->before, $query->size + 1);
            $more = count($users) > $query->size;

            // Read backwards the surplus row is the farthest one: the first.
            return self::page($more ? array_slice($users, offset: 1) : $users, hasPrev: $more, hasNext: true);
        }

        $after = $query->after ?? 0;
        $users = $this->users->page($after, $query->size + 1);

        return self::page(
            array_slice($users, offset: 0, length: $query->size),
            hasPrev: $after > 0,
            hasNext: count($users) > $query->size,
        );
    }

    /**
     * @param list<User> $users
     *
     * @return Page<User>
     */
    private static function page(array $users, bool $hasPrev, bool $hasNext): Page
    {
        return new Page(
            $users,
            $hasPrev && $users !== [] ? $users[0]->id : null,
            $hasNext && $users !== [] ? $users[array_key_last($users)]->id : null,
        );
    }

    // #endregion page
}
