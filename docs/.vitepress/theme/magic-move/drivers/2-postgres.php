// PostgreSQL | DB_SSLMODE instead of DB_CHARSET; callers are unchanged.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(Postgres::fromEnvironment()),
);
