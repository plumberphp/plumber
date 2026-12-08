// SQLite | A file, or new Sqlite() in memory for tests. Foreign keys on.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(new Sqlite('/var/lib/app/app.db')),
);
