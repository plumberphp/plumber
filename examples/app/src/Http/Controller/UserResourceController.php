<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Http\Presenter\UserPresenter;
use App\Http\Presenter\UserProblems;
use App\JsonApi\ApiProblem;
use App\JsonApi\CursorLinks;
use App\JsonApi\JsonApiResponder;
use App\JsonApi\PageQuery;
use App\JsonApi\ResourceDocument;
use App\Shared\Error\InvalidInput;
use App\Shared\Validation\Validation;
use App\User\Entity\User;
use App\User\Enum\UserAction;
use App\User\Error\VersionMismatch;
use App\User\Lifecycle\UserLifecycle;
use App\User\UseCase\GetUser;
use App\User\UseCase\ListUsers;
use App\User\UseCase\RegisterUser;
use App\User\UseCase\UpdateUser;
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Respect\Validation\ValidatorBuilder as v;

/**
 * Users as a JSON:API resource, mounted under /v1 in bootstrap.php with JsonApiMiddleware, Authenticate and RequireScope
 * around it (reads need the users:read scope, writes users:write). The same domain as UserController (the same RegisterUser use case), another wire format:
 *
 * HTTP only: it parses the request, calls one use case per endpoint and shapes the answer (UserPresenter,
 * UserProblems); no repository is injected here.
 *
 * - GET /v1/users: cursor pagination (page[size], page[after], page[before]) with first/prev/next links;
 * - GET /v1/users/{id}: an ETag (the user's version), 304 for a matching If-None-Match;
 * - POST /v1/users: 201 with Location and ETag, field errors pointing into the document;
 * - PATCH /v1/users/{id}: optimistic concurrency, If-Match required (428), a stale one refused (412);
 * - POST /v1/users/{id}/{suspend|reactivate|close}: the lifecycle, a state machine (UserLifecycle).
 */
final readonly class UserResourceController
{
    public function __construct(
        private JsonApiResponder $responder,
        private UserPresenter $presenter,
    ) {}

    #[Route(Method::Get, '/users', name: 'v1.users.index')]
    public function index(ServerRequestInterface $request, ListUsers $list, CursorLinks $links): ResponseInterface
    {
        $query = PageQuery::fromQuery($request->getQueryParams());
        $page = $list($query);

        return $this->responder->collection(
            array_map($this->presenter->resource(...), $page->items),
            $links->for('v1.users.index', $request, $query, $page),
            ['page' => ['size' => $query->size]],
        );
    }

    #[Route(Method::Get, '/users/{id:\d+}', name: 'v1.users.show')]
    public function show(
        int $id,
        ServerRequestInterface $request,
        ResponseFactoryInterface $responses,
        GetUser $get,
    ): ResponseInterface {
        $user = $get($id)->unwrapOrElse(UserProblems::raise(...));
        $etag = UserPresenter::etag($user);

        // A client that already holds this version gets no body: the cheapest answer there is.
        if (self::matches($request->getHeaderLine('If-None-Match'), $etag)) {
            return $responses->createResponse(304)->withHeader('ETag', $etag);
        }

        return $this->responder->resource($this->presenter->resource($user), headers: ['ETag' => $etag]);
    }

    #[Route(Method::Post, '/users', name: 'v1.users.create')]
    public function create(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        $attributes = ResourceDocument::attributes($request, UserPresenter::TYPE, id: null);

        $user = $register($attributes)->unwrapOrElse(UserProblems::raise(...));
        $resource = $this->presenter->resource($user);

        return $this->responder->resource($resource, 201, [
            'Location' => $resource->self,
            'ETag' => UserPresenter::etag($user),
        ]);
    }

    #[Route(Method::Patch, '/users/{id:\d+}', name: 'v1.users.update')]
    public function update(
        int $id,
        ServerRequestInterface $request,
        GetUser $get,
        UpdateUser $update,
    ): ResponseInterface {
        $current = self::unchanged($get($id)->unwrapOrElse(UserProblems::raise(...)), $request);
        $changes = ResourceDocument::attributes($request, UserPresenter::TYPE, id: (string) $id);

        // A write between the read above and this one fails as VersionMismatch: the If-Match was right a moment ago.
        $user = $update($current, $changes)->unwrapOrElse(UserProblems::raise(...));

        return $this->responder->resource($this->presenter->resource($user), headers: [
            'ETag' => UserPresenter::etag($user),
        ]);
    }

    /**
     * POST /v1/users/{id}/suspend, /reactivate, /close: a step of the user's lifecycle (UserLifecycle, a state
     * machine). Like PATCH, it needs If-Match. A step the current status doesn't allow is a 409; a refused guard is
     * a 422 naming its reason, e.g. {"meta": {"reason": "..."}} missing from a suspension.
     */
    #[Route(Method::Post, '/users/{id:\d+}/{action:suspend|reactivate|close}', name: 'v1.users.action')]
    public function act(
        int $id,
        string $action,
        ServerRequestInterface $request,
        GetUser $get,
        UserLifecycle $lifecycle,
    ): ResponseInterface {
        $current = self::unchanged($get($id)->unwrapOrElse(UserProblems::raise(...)), $request);

        /** @var array{meta?: array<string, mixed>} $document */
        $document = Validation::check(
            v::keyOptional('meta', v::named('meta', v::arrayType())),
            $request->getParsedBody() ?? [],
        )->unwrapOrElse(static fn(InvalidInput $e): never => throw ApiProblem::invalid($e, pointer: ''));

        $user = $lifecycle
            ->apply($current, UserAction::from($action), $document['meta'] ?? [])
            ->unwrapOrElse(UserProblems::raise(...));

        return $this->responder->resource($this->presenter->resource($user), headers: [
            'ETag' => UserPresenter::etag($user),
        ]);
    }

    /**
     * The user, as long as the client's If-Match names its current version: 428 without one, 412 when stale.
     */
    private static function unchanged(User $current, ServerRequestInterface $request): User
    {
        $ifMatch = $request->getHeaderLine('If-Match');
        if ($ifMatch === '') {
            throw new ApiProblem(428, 'Precondition Required', 'Send If-Match with the ETag of the user you changed.');
        }

        if (!self::matches($ifMatch, UserPresenter::etag($current))) {
            throw UserProblems::from(new VersionMismatch($current->id, $current->version));
        }

        return $current;
    }

    /**
     * If-Match and If-None-Match hold "*" or a list of ETags. Weak ones (W/"...") never match here: both checks need
     * the exact bytes, and this server only sends strong ETags.
     */
    private static function matches(string $header, string $etag): bool
    {
        return trim($header) === '*' || in_array($etag, array_map(trim(...), explode(',', $header)), strict: true);
    }
}
