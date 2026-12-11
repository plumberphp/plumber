-- The account's lifecycle state (UserLifecycle): active, suspended or closed. Changed only through its transitions.
ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active';
