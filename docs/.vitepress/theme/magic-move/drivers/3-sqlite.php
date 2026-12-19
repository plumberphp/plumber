// SQLite | DB_PATH, or new Sqlite() in memory for tests. Foreign keys on.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(Sqlite::fromEnvironment()),
);
