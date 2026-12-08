// PostgreSQL | Same variables, port 5432. Swap the driver; repositories keep asking for DatabaseInterface.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    Postgres::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException("{$e->name} is not usable."),
    ),
));
