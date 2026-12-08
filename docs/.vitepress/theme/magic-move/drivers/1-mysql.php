// MySQL | DB_* variables; fromEnvironment() returns an Err, never throws.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(MySql::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never
            => throw new LogicException("{$e->name} is not usable."),
    )),
);
