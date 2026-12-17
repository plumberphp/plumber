CREATE TABLE tasks (
    id CHAR(36) NOT NULL PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    done BOOLEAN NOT NULL DEFAULT FALSE,
    rev INT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only change feed: what the realtime stream tails. `seq` is the cursor a client resumes from.
-- Rows are never updated; PdoTaskRepository keeps the last 10,000 and deletes the rest on every write.
CREATE TABLE changes (
    seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(6) NOT NULL,
    task_id CHAR(36) NOT NULL,
    rev INT UNSIGNED NOT NULL,
    task TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
