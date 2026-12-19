<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Shared\Error\InvalidInput;
use App\User\Contract\UserRepositoryInterface as UserRepository;
use App\User\Dto\NewUser;
use App\User\Entity\User;
use App\User\Error\{EmailTaken, UserNotFound};
use App\User\UseCase\RegisterUser;
use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Routing\Attribute\Route;
use Plumber\Routing\Contract\RouterInterface as Router;
use Psr\{Http\Message\ResponseInterface as Response, Http\Message\ServerRequestInterface as Request};

/**
 * Constructor injection of interfaces (UserRepository, Router) and services (Responder,
 * RegisterUser); the container picks the implementations bound in bootstrap.php.
 */
final readonly class UserController
{
    private const int PAGE_SIZE = 50;

    public function __construct(
        private UserRepository $users,
        private Responder $respond,
        private Router $router,
    ) {}

    /**
     * Keyset pagination: `?after=<last id seen>`. Pages are bounded, so the list can't grow a response (or the
     * worker's memory) without limit.
     *
     * @return array{data: list<User>, next: ?string} JsonSerializable entities, encoded by the framework
     */
    #[Route(Method::Get, '/users', name: 'users.index')]
    public function index(Request $request): array
    {
        $after = $request->getQueryParams()['after'] ?? '0';
        $after = is_string($after) ? filter_var($after, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        if ($after === false) {
            throw new HttpException(Status::BadRequest, 'The after parameter must be a non-negative integer.');
        }

        $users = $this->users->page($after, self::PAGE_SIZE);
        $last = count($users) === self::PAGE_SIZE ? $users[self::PAGE_SIZE - 1] : null;

        return [
            'data' => $users,
            'next' => $last === null ? null : $this->router->url('users.index', ['after' => $last->id]),
        ];
    }

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): User
    {
        return $this->users
            ->find($id)
            ->unwrapOrElse(
                static fn(UserNotFound $e): never => throw new HttpException(
                    Status::NotFound,
                    "User {$e->id} not found.",
                ),
            );
    }

    // #region store
    /**
     * The use case is injected per call (method injection) next to the request.
     */
    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(Request $request, RegisterUser $register): Response
    {
        $input = $request->getParsedBody();

        return NewUser::fromInput(is_array($input) ? $input : [])
            ->andThen($register)
            ->match(
                ok: fn(User $user): Response => $this->respond->json($user, Status::Created, [
                    'location' => $this->router->url('users.show', ['id' => $user->id]),
                ]),
                err: fn(InvalidInput|EmailTaken $error): Response => match (true) {
                    $error instanceof InvalidInput => $this->respond->json([
                        'errors' => $error->errors,
                    ], Status::UnprocessableContent),
                    default => $this->respond->json([
                        'error' => "{$error->email} is already registered.",
                    ], Status::Conflict),
                },
            );
    }

    // #endregion store

    /**
     * Registered in bootstrap.php inside an API-key protected group, not by attribute.
     */
    public function destroy(int $id): Response
    {
        return $this->users
            ->remove($id)
            ->match(
                ok: fn(): Response => $this->respond->noContent(),
                err: static fn(UserNotFound $e): never => throw new HttpException(
                    Status::NotFound,
                    "User {$e->id} not found.",
                ),
            );
    }
}
