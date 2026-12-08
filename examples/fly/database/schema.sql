-- Applied on every start by bin/migrate.php, so every statement must be safe to run again.

-- Readers don't block the writer. Stored in the file: set once, kept.
PRAGMA journal_mode = WAL;

CREATE TABLE IF NOT EXISTS notes (
    id INTEGER PRIMARY KEY,
    text TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
