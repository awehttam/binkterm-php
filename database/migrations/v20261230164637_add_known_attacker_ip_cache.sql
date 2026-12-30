-- Migration: 20261230164637 - add known attacker ip cache
-- Created: 2026-12-30 16:46:37 UTC

-- Add your SQL statements here
-- Each statement should end with semicolon followed by newline

-- Example:
-- ALTER TABLE users ADD COLUMN new_field VARCHAR(100);

-- CREATE INDEX idx_new_field ON users(new_field);


-- Cached list of addresses that recently attacked NetAPI honeypots, refreshed by
-- scripts/update_known_attacker_list.php (registration screening)
CREATE TABLE IF NOT EXISTS known_attacker_ips (
    ip_address INET PRIMARY KEY,
    last_seen TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
