-- SQLite 3.37+. Applied on every start by bin/migrate.php, so every statement must be safe to run again.
-- buyer holds the buyer's name, email, phone and address: base64(nonce || XChaCha20-Poly1305 ciphertext), sealed
-- by the app. The database never sees a key or the plaintext.

-- Readers don't block the writer (the rotation writes while requests read). Stored in the file: set once, kept.
PRAGMA journal_mode = WAL;

-- STRICT: a value of the wrong type is refused instead of stored as whatever SQLite makes of it.
CREATE TABLE IF NOT EXISTS marketplace_orders (
    id INTEGER PRIMARY KEY,
    marketplace TEXT NOT NULL,
    external_id TEXT NOT NULL,
    total_minor INTEGER NOT NULL,
    currency TEXT NOT NULL,
    buyer TEXT NOT NULL,
    buyer_email_index TEXT NOT NULL, -- HMAC-SHA256 of the lower-cased email, hex
    key_id INTEGER NOT NULL,         -- the ENCRYPTION_KEYS entry that sealed buyer
    UNIQUE (marketplace, external_id)
) STRICT;

CREATE INDEX IF NOT EXISTS marketplace_orders_buyer_email ON marketplace_orders (buyer_email_index);
-- The rotation finds the rows still on an older key without reading the table.
CREATE INDEX IF NOT EXISTS marketplace_orders_key ON marketplace_orders (key_id);
