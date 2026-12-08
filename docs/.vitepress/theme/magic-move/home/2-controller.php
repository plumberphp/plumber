// #[Route] | An attribute route: the container builds the controller and injects the repository.
final readonly class UserController
{
    public function __construct(
        private UserRepositoryInterface $users,
    ) {}

    #[Route(Method::Get, '/users/{id:\d+}', name: 'users.show')]
    public function show(int $id): User
    {
        return $this->users->find($id)->unwrap();
    }
}

$app->controllers(UserController::class);
