-- Signed webhooks handled lately (App\Extension\Webhooks\Store\PdoSeenSet), so a sender's retry or a replay is
-- acknowledged without being handled again. id is the SHA-256 of the webhook-id: any id fits, compared byte for byte.
-- Plain SQL that SQLite, PostgreSQL and MySQL all accept.
CREATE TABLE webhook_seen (
    id CHAR(64) NOT NULL PRIMARY KEY,
    seen_at BIGINT NOT NULL
);

CREATE INDEX webhook_seen_age ON webhook_seen (seen_at);
