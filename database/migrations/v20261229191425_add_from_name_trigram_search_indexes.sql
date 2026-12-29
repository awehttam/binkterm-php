-- Trigram index for echomail.from_name.
-- Message search ORs from_name with subject and message_text, which already have
-- trigram indexes; without this one PostgreSQL has to scan the whole table.

CREATE EXTENSION IF NOT EXISTS pg_trgm;

CREATE INDEX IF NOT EXISTS idx_echomail_from_name_trgm ON echomail USING GIN (from_name gin_trgm_ops);
