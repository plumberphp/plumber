// PostgreSQL | No DB_CHARSET; DB_SSLMODE is libpq's. Callers are unchanged.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(Postgres::fromEnvironment()),
);
