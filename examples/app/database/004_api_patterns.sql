-- Idempotency-Key: the first response to each (caller, key), replayed to a retry. status is NULL while the first
-- request is still running. Rows older than a day are ignored and replaced.
CREATE TABLE idempotency_keys (
    principal VARCHAR(100) NOT NULL,
    idempotency_key VARCHAR(255) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    status SMALLINT NULL,
    headers TEXT NULL,
    body MEDIUMTEXT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (principal, idempotency_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Fixed-window rate limits, shared by every worker: hits in the window that started at window_start. Rows of ended
-- windows are deleted by window_start.
CREATE TABLE rate_limits (
    bucket VARCHAR(191) NOT NULL PRIMARY KEY,
    window_start BIGINT NOT NULL,
    hits INT NOT NULL,
    KEY rate_limits_age (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
