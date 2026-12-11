<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\JsonApi\ApiProblem;
use App\JsonApi\JsonApiResponder;
use App\JsonApi\PageQuery;
use App\JsonApi\ResourceObject;
use App\Shared\Error\InvalidInput;
use App\Shared\Validation\Validation;
use App\User\Contract\UserRepositoryInterface;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Enum\UserAction;
use App\User\Error\EmailTaken;
use App\User\Error\TransitionRefused;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use App\User\Lifecycle\UserLifecycle;
use App\User\UseCase\RegisterUser;
use DateTimeInterface;
use Dudas\StateMachine\Blocker;
use Plumber\Http\Enum\Method;
use Plumber\Routing\Attribute\Route;
use Plumber\Routing\Router;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Respect\Validation\ValidatorBuilder as v;

/**
 * Users as a JSON:API resource, mounted under /v1 in bootstrap.php with JsonApiMiddleware, Authenticate and RequireScope
 * around it (reads need the users:read scope, writes users:write). The same domain as UserController (the same repository, the
 * same RegisterUser use case), another wire format:
 *
 * - GET /v1/users: cursor pagination (page[size], page[after], page[before]) with first/prev/next links;
 * - GET /v1/users/{id}: an ETag (the user's version), 304 for a matching If-None-Match;
 * - POST /v1/users: 201 with Location and ETag, field errors pointing into the document;
 * - PATCH /v1/users/{id}: optimistic concurrency, If-Match required (428), a stale one refused (412);
 * - POST /v1/users/{id}/{suspend|reactivate|close}: the lifecycle, a state machine (UserLifecycle).
 */
final readonly class UserResourceController
{
    private const string TYPE = 'users';

    public function __construct(
        private UserRepositoryInterface $users,
        private JsonApiResponder $responder,
        private Router $router,
    ) {}

    #[Route(Method::Get, '/users', name: 'v1.users.index')]
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $page = PageQuery::fromQuery($request->getQueryParams());

        [$users, $hasPrev, $hasNext] = $this->slice($page);

        $first = $users[0] ?? null;
        $last = $users === [] ? null : $users[count($users) - 1];
        $size = ['page[size]' => $page->size];

        return $this->responder->collection(
            array_map($this->resource(...), $users),
            [
                'self' => (string) $request->getUri(),
                'first' => $this->router->url('v1.users.index', $size),
                'prev' => $hasPrev && $first !== null
                    ? $this->router->url('v1.users.index', [...$size, 'page[before]' => $first->id])
                    : null,
                'next' => $hasNext && $last !== null
                    ? $this->router->url('v1.users.index', [...$size, 'page[after]' => $last->id])
                    : null,
            ],
            ['page' => ['size' => $page->size]],
        );
    }

    /**
     * The page, and whether a page lies before and after it. One row more than the page shows whether another lies
     * further in the direction of travel; the other direction has one whenever the client came through a cursor.
     *
     * @return array{list<User>, bool, bool}
     */
    private function slice(PageQuery $page): array
    {
        if ($page->before !== null) {
            $users = $this->users->pageBefore($page->before, $page->size + 1);
            $hasPrev = count($users) > $page->size;

            return [$hasPrev ? array_slice($users, offset: 1) : $users, $hasPrev, true];
        }

        $after = $page->after ?? 0;
        $users = $this->users->page($after, $page->size + 1);

        return [array_slice($users, offset: 0, length: $page->size), $after > 0, count($users) > $page->size];
    }

    #[Route(Method::Get, '/users/{id:\d+}', name: 'v1.users.show')]
    public function show(
        int $id,
        ServerRequestInterface $request,
        ResponseFactoryInterface $responses,
    ): ResponseInterface {
        $user = $this->find($id);
        $etag = self::etag($user);

        // A client that already holds this version gets no body: the cheapest answer there is.
        if (self::matches($request->getHeaderLine('If-None-Match'), $etag)) {
            return $responses->createResponse(304)->withHeader('ETag', $etag);
        }

        return $this->responder->resource($this->resource($user), headers: ['ETag' => $etag]);
    }

    #[Route(Method::Post, '/users', name: 'v1.users.create')]
    public function create(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        $attributes = self::attributes($request, id: null);

        $user = $register($attributes)->unwrapOrElse(
            static fn(InvalidInput|EmailTaken $e): never => throw match (true) {
                $e instanceof InvalidInput => ApiProblem::invalid($e),
                $e instanceof EmailTaken => self::emailTaken($e),
            },
        );
        $resource = $this->resource($user);

        return $this->responder->resource($resource, 201, ['Location' => $resource->self, 'ETag' => self::etag($user)]);
    }

    #[Route(Method::Patch, '/users/{id:\d+}', name: 'v1.users.update')]
    public function update(int $id, ServerRequestInterface $request): ResponseInterface
    {
        $current = $this->findUnchanged($id, $request);

        // PATCH sends only what changes: the rest comes from the stored user, then the whole is validated again.
        $changes = NewUser::fromInput([
            'name' => $current->name,
            'email' => $current->email,
            ...self::attributes($request, id: (string) $id),
        ])->unwrapOrElse(static fn(InvalidInput $e): never => throw ApiProblem::invalid($e));

        $user = $this->users
            ->update($id, $current->version, $changes)
            ->unwrapOrElse(
                static fn(UserNotFound|VersionMismatch|EmailTaken $e): never => throw match (true) {
                    $e instanceof UserNotFound => self::notFound($e->id),
                    // Someone wrote between the read above and this write: the If-Match was right a moment ago.
                    $e instanceof VersionMismatch => self::stale($e),
                    $e instanceof EmailTaken => self::emailTaken($e),
                },
            );

        return $this->responder->resource($this->resource($user), headers: ['ETag' => self::etag($user)]);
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
        UserLifecycle $lifecycle,
    ): ResponseInterface {
        $current = $this->findUnchanged($id, $request);

        /** @var array{meta?: array<string, mixed>} $document */
        $document = Validation::check(
            v::keyOptional('meta', v::named('meta', v::arrayType())),
            $request->getParsedBody() ?? [],
        )->unwrapOrElse(static fn(InvalidInput $e): never => throw ApiProblem::invalid($e, pointer: ''));

        $user = $lifecycle
            ->apply($current, UserAction::from($action), $document['meta'] ?? [])
            ->unwrapOrElse(
                static fn(TransitionRefused|VersionMismatch|UserNotFound $e): never => throw match (true) {
                    $e instanceof TransitionRefused => self::refused($e),
                    $e instanceof VersionMismatch => self::stale($e),
                    $e instanceof UserNotFound => self::notFound($e->id),
                },
            );

        return $this->responder->resource($this->resource($user), headers: ['ETag' => self::etag($user)]);
    }

    /**
     * The user, as long as the client's If-Match names its current version: 428 without one, 412 when stale.
     */
    private function findUnchanged(int $id, ServerRequestInterface $request): User
    {
        $ifMatch = $request->getHeaderLine('If-Match');
        if ($ifMatch === '') {
            throw new ApiProblem(428, 'Precondition Required', 'Send If-Match with the ETag of the user you changed.');
        }

        $current = $this->find($id);
        if (!self::matches($ifMatch, self::etag($current))) {
            throw self::stale(new VersionMismatch($id, $current->version));
        }

        return $current;
    }

    private function find(int $id): User
    {
        return $this->users->find($id)->unwrapOrElse(static fn(UserNotFound $e): never => throw self::notFound($e->id));
    }

    private function resource(User $user): ResourceObject
    {
        return new ResourceObject(
            self::TYPE,
            (string) $user->id,
            [
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status->value,
                'createdAt' => $user->createdAt->format(DateTimeInterface::ATOM),
            ],
            $this->router->url('v1.users.show', ['id' => $user->id]),
        );
    }

    /**
     * The request document's attributes, once it is a resource object of this type: {"data": {"type": "users",
     * "attributes": {...}}}, with the URL's id on a PATCH and none on a POST, since this server makes the ids.
     * Respect checks the shape (422, pointing at the member); the spec gives type and id their own statuses.
     *
     * @return array<array-key, mixed>
     */
    private static function attributes(ServerRequestInterface $request, ?string $id): array
    {
        $rules = v::key('data', v::named('data', v::arrayType()
            ->key('type', v::named('type', v::stringType()))
            ->keyOptional('id', v::named('id', v::stringType()))
            ->key('attributes', v::named('attributes', v::arrayType()))));

        /** @var array{data: array{type: string, id?: string, attributes: array<array-key, mixed>}} $document */
        $document = Validation::check($rules, $request->getParsedBody() ?? [])->unwrapOrElse(
            static fn(InvalidInput $e): never => throw ApiProblem::invalid($e, pointer: ''),
        );
        $data = $document['data'];

        if ($data['type'] !== self::TYPE) {
            throw self::conflict('/data/type', "This collection holds \"users\", not \"{$data['type']}\".");
        }
        if ($id === null && array_key_exists('id', $data)) {
            throw new ApiProblem(403, 'Forbidden', 'This server makes the ids: leave out data.id.', [
                ['detail' => 'Client-generated ids are not supported.', 'source' => ['pointer' => '/data/id']],
            ]);
        }
        if ($id !== null && ($data['id'] ?? null) !== $id) {
            throw self::conflict('/data/id', "data.id must be \"{$id}\", the id in the URL.");
        }

        return $data['attributes'];
    }

    private static function etag(User $user): string
    {
        return "\"{$user->version}\"";
    }

    /**
     * If-Match and If-None-Match hold "*" or a list of ETags. Weak ones (W/"...") never match here: both checks need
     * the exact bytes, and this server only sends strong ETags.
     */
    private static function matches(string $header, string $etag): bool
    {
        return trim($header) === '*' || in_array($etag, array_map(trim(...), explode(',', $header)), strict: true);
    }

    private static function notFound(int $id): ApiProblem
    {
        return new ApiProblem(404, 'Not Found', "User {$id} not found.");
    }

    private static function emailTaken(EmailTaken $e): ApiProblem
    {
        return new ApiProblem(409, 'Conflict', "{$e->email} is already registered.", [
            ['detail' => "{$e->email} is already registered.", 'source' => ['pointer' => '/data/attributes/email']],
        ]);
    }

    private static function conflict(string $pointer, string $detail): ApiProblem
    {
        return new ApiProblem(409, 'Conflict', $detail, [['detail' => $detail, 'source' => ['pointer' => $pointer]]]);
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

    private static function stale(VersionMismatch $e): ApiProblem
    {
        return new ApiProblem(
            412,
            'Precondition Failed',
            "User {$e->id} changed since you read it: fetch it again, then retry.",
            headers: ['ETag' => "\"{$e->current}\""],
        );
    }
}
