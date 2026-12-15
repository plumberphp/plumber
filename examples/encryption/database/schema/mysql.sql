-- MySQL 8.0+ and MariaDB 10.5+. Applied on every start by bin/migrate.php, so it must be safe to run again.
-- buyer holds the buyer's name, email, phone and address: base64(nonce || XChaCha20-Poly1305 ciphertext), sealed
-- by the app. The database never sees a key or the plaintext.
--
-- The indexes are inside CREATE TABLE: MySQL has no CREATE INDEX IF NOT EXISTS (MariaDB has).
-- ascii_bin for the base64 and hex columns: one byte per character, and compared byte by byte, where the default
-- utf8mb4 collation would compare them case-insensitively.
CREATE TABLE IF NOT EXISTS marketplace_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    marketplace VARCHAR(32) NOT NULL,
    external_id VARCHAR(64) NOT NULL,
    total_minor BIGINT NOT NULL,
    currency CHAR(3) NOT NULL,
    buyer TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    buyer_email_index CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- HMAC-SHA256 of the lower-cased email
    key_id INT UNSIGNED NOT NULL, -- the ENCRYPTION_KEYS entry that sealed buyer
    UNIQUE KEY marketplace_orders_external (marketplace, external_id),
    KEY marketplace_orders_buyer_email (buyer_email_index),
    KEY marketplace_orders_key (key_id) -- the rotation finds the rows still on an older key without a full scan
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;
