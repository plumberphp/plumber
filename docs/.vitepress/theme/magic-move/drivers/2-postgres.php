// PostgreSQL | Same variables plus DB_SSLMODE; callers are unchanged.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(Postgres::fromEnvironment()->unwrapOrElse(
        static fn(MissingSetting|InvalidSetting $e): never
            => throw new LogicException("{$e->name} is not usable."),
    )),
);
