<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\User\Contract\UserRepositoryInterface;
use App\User\Entity\User;
use App\User\Error\EmailTaken;
use App\User\Error\InvalidInput;
use App\User\Error\UserNotFound;
use App\User\UseCase\RegisterUser;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Http\Responder;
use NandorDudas\Plumber\Routing\Attribute\Route;
use NandorDudas\Plumber\Routing\Contract\RouterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Constructor injection of interfaces (UserRepositoryInterface, RouterInterface) and services (Responder,
 * RegisterUser); the container picks the implementations bound in bootstrap.php.
 */
final readonly class UserController
{
    private const int PAGE_SIZE = 50;

    public function __construct(
        private UserRepositoryInterface $users,
        private Responder $respond,
        private RouterInterface $router,
    ) {}

    /**
     * Keyset pagination: `?after=<last id seen>`. Pages are bounded, so the list can't grow a response (or the
     * worker's memory) without limit.
     *
     * @return array{data: list<User>, next: ?string} JsonSerializable entities, encoded by the framework
     */
    #[Route(Method::Get, '/users', name: 'users.index')]
    public function index(ServerRequestInterface $request): array
    {
        $after = $request->getQueryParams()['after'] ?? '0';
        $after = is_string($after) ? filter_var($after, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        if ($after === false) {
            throw new HttpException(400, 'The after parameter must be a non-negative integer.');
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
                static fn(UserNotFound $e): never => throw new HttpException(404, "User {$e->id} not found."),
            );
    }

    /**
     * The use case is injected per call (method injection) next to the request.
     */
    #[Route(Method::Post, '/users', name: 'users.store')]
    public function store(ServerRequestInterface $request, RegisterUser $register): ResponseInterface
    {
        $input = $request->getParsedBody();

        return $register(is_array($input) ? $input : [])->match(
            ok: fn(User $user): ResponseInterface => $this->respond->json($user, 201, [
                'location' => $this->router->url('users.show', ['id' => $user->id]),
            ]),
            err: fn(InvalidInput|EmailTaken $error): ResponseInterface => match (true) {
                $error instanceof InvalidInput => $this->respond->json(['errors' => $error->errors], 422),
                default => $this->respond->json(['error' => "{$error->email} is already registered."], 409),
            },
        );
    }

    /**
     * Registered in bootstrap.php inside an API-key protected group, not by attribute.
     */
    public function destroy(int $id): ResponseInterface
    {
        return $this->users
            ->remove($id)
            ->match(
                ok: fn(): ResponseInterface => $this->respond->noContent(),
                err: static fn(UserNotFound $e): never => throw new HttpException(404, "User {$e->id} not found."),
            );
    }
}
