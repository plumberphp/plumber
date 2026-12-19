// 404 | Errors are answers: the Result's error becomes a 404, rendered as JSON by ErrorMiddleware.
final readonly class UserController
{
    public function __construct(
        private UserRepository $users,
    ) {}

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): User
    {
        return $this->users
            ->find($id)
            ->unwrapOrElse(
                static fn(UserNotFound $e): never =>
                    throw new HttpException(
                        Status::NotFound,
                        "User {$e->id} not found.",
                    ),
            );
    }
}

$app->controllers(UserController::class);
