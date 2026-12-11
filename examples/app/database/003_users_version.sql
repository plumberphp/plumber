-- The version every update raises: GET /v1/users/{id} sends it as the ETag, PATCH compares it (If-Match).
ALTER TABLE users ADD COLUMN version INT UNSIGNED NOT NULL DEFAULT 1;
