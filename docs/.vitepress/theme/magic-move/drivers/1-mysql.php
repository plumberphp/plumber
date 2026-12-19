// MySQL | DB_* variables; a required one unset or a bad one throws.
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface =>
    new Database(MySql::fromEnvironment()),
);
