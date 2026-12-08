// Your own | Any PDO driver: how to connect, and how to tell a lost connection from a failed statement.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    new SqlServer('sqlsrv:Server=db;Database=app', 'app', (string) getenv('DB_PASSWORD')),
));

final readonly class SqlServer implements DriverInterface
{
    public function __construct(private string $dsn, private string $user, #[\SensitiveParameter] private string $password) {}

    public function connect(): PDO
    {
        return new PDO($this->dsn, $this->user, $this->password, Database::PDO_DEFAULTS);
    }

    public function isConnectionLost(PDOException $e): bool
    {
        return str_starts_with((string) ($e->errorInfo[0] ?? ''), '08'); // SQLSTATE class 08
    }
}
