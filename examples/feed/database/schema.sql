-- Applied on every start by bin/migrate.php, so every statement must be safe to run again.

-- Readers don't block the writer: a download that runs for an hour never holds up a write. Stored in the file.
PRAGMA journal_mode = WAL;

CREATE TABLE IF NOT EXISTS products (
    id INTEGER PRIMARY KEY, -- the feed walks the table by this key, batch after batch
    sku TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    description TEXT NOT NULL,
    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),
    currency TEXT NOT NULL,
    stock INTEGER NOT NULL CHECK (stock >= 0)
) STRICT;

-- The feed's version: one row, moved forward by every change to products, so a request can tell whether a client's
-- copy is current (ETag, Last-Modified) with one primary-key read, before it streams anything.
CREATE TABLE IF NOT EXISTS feed_version (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    version INTEGER NOT NULL,
    changed_at TEXT NOT NULL -- UTC, YYYY-MM-DD HH:MM:SS
) STRICT;
INSERT OR IGNORE INTO feed_version (id, version, changed_at) VALUES (1, 1, CURRENT_TIMESTAMP);

CREATE TRIGGER IF NOT EXISTS products_inserted AFTER INSERT ON products BEGIN
    UPDATE feed_version SET version = version + 1, changed_at = CURRENT_TIMESTAMP WHERE id = 1;
END;
CREATE TRIGGER IF NOT EXISTS products_updated AFTER UPDATE ON products BEGIN
    UPDATE feed_version SET version = version + 1, changed_at = CURRENT_TIMESTAMP WHERE id = 1;
END;
CREATE TRIGGER IF NOT EXISTS products_deleted AFTER DELETE ON products BEGIN
    UPDATE feed_version SET version = version + 1, changed_at = CURRENT_TIMESTAMP WHERE id = 1;
END;
