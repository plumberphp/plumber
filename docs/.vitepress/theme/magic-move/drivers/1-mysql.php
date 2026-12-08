// MySQL | MySQL or MariaDB from DB_* variables: fromEnvironment() returns Err(MissingSetting|InvalidSetting) instead of throwing.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database(
    MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never => throw new LogicException("{$e->name} is not usable."),
    ),
));
