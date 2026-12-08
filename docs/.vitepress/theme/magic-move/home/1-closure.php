// Closure | A closure route: {id} arrives cast to int, and "/users/abc" never reaches it (404).
$app = new App();

$app->get('/users/{id:\d+}', static fn(int $id): array => ['id' => $id]);

new SapiRuntime()->run($app);
