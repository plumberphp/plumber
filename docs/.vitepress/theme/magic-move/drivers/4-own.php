// Your own | Any PDO driver: connect, spot a lost connection, lock or refuse.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(new SqlServer(
        'sqlsrv:Server=db;Database=app', 'app', getenv('DB_PASSWORD') ?: '',
    )),
);

final readonly class SqlServer implements DriverInterface
{
    public function __construct(
        private string $dsn,
        private string $user,
        #[\SensitiveParameter] private string $password,
    ) {}

    public function connect(): PDO
    {
        return new PDO(
            $this->dsn, $this->user, $this->password, Database::PDO_DEFAULTS,
        );
    }

    public function isConnectionLost(PDOException $e): bool
    {
        // SQLSTATE class 08: connection exception
        return str_starts_with((string) ($e->errorInfo[0] ?? ''), '08');
    }

    public function isParameterMismatch(PDOException $e): bool
    {
        return false; // SQL Server reports it as HY093, which Database recognises
    }

    // No advisory locks in this driver: Database::lock() would throw.
    public function tryLock(PDO $pdo, string $name): bool
    {
        throw new LogicException('SQL Server locks are not supported.');
    }

    public function unlock(PDO $pdo, string $name): void {}
}
