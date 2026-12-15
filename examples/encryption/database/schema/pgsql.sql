-- PostgreSQL 12+. Applied on every start by bin/migrate.php, so every statement must be safe to run again.
-- buyer holds the buyer's name, email, phone and address: base64(nonce || XChaCha20-Poly1305 ciphertext), sealed
-- by the app. The database never sees a key or the plaintext.
--
-- TEXT, not BYTEA: PDO binds a string parameter as text, and raw ciphertext bytes aren't valid UTF-8.
CREATE TABLE IF NOT EXISTS marketplace_orders (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    marketplace VARCHAR(32) NOT NULL,
    external_id VARCHAR(64) NOT NULL,
    total_minor BIGINT NOT NULL,
    currency CHAR(3) NOT NULL,
    buyer TEXT NOT NULL,
    buyer_email_index CHAR(64) NOT NULL, -- HMAC-SHA256 of the lower-cased email, hex
    key_id INTEGER NOT NULL,             -- the ENCRYPTION_KEYS entry that sealed buyer
    CONSTRAINT marketplace_orders_external UNIQUE (marketplace, external_id)
);

CREATE INDEX IF NOT EXISTS marketplace_orders_buyer_email ON marketplace_orders (buyer_email_index);
-- The rotation finds the rows still on an older key without a full scan.
CREATE INDEX IF NOT EXISTS marketplace_orders_key ON marketplace_orders (key_id);
