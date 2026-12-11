<?php

declare(strict_types=1);

// The layers of the /v1 users API: router → controller → use case → repository → database. A layer talks to the one
// below it and to nothing further down.

arch('the /v1 controller reaches data only through use cases')
    ->expect('App\Http\Controller\UserResourceController')
    ->not->toUse(['App\User\Contract\UserRepositoryInterface', 'App\User\Repository', 'Plumber\Database']);

arch('presenters and the JSON:API edge know no storage')
    ->expect(['App\Http\Presenter', 'App\JsonApi'])
    ->not->toUse(['App\User\Contract\UserRepositoryInterface', 'App\User\Repository', 'Plumber\Database']);

arch('use cases and entities know no HTTP')
    ->expect(['App\User\UseCase', 'App\User\Entity', 'App\User\Lifecycle'])
    ->not->toUse(['Psr\Http', 'Plumber\Http', 'App\Http', 'App\JsonApi\ApiProblem']);

arch('the domain does not depend on a repository implementation')
    ->expect(['App\User\UseCase', 'App\User\Entity'])
    ->not->toUse('App\User\Repository');
