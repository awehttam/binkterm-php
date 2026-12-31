-- Terminal server code sign-in (emailed one-time code, authenticator app).

-- One row per code request, including requests for unknown accounts so that the
-- send limits apply to them too. Rows are purged after an hour.
CREATE TABLE IF NOT EXISTS terminal_signin_codes (
    id             SERIAL       PRIMARY KEY,
    purpose        VARCHAR(10)  NOT NULL,   -- 'login' or 'verify'
    user_id        INTEGER      REFERENCES users(id) ON DELETE CASCADE,
    identifier     VARCHAR(255) NOT NULL,
    ip_address     VARCHAR(45),
    email          VARCHAR(255),
    code_hash      VARCHAR(255) NOT NULL,
    challenge_hash VARCHAR(64)  NOT NULL UNIQUE,
    attempts       INTEGER      NOT NULL DEFAULT 0,
    consumed_at    TIMESTAMPTZ,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    expires_at     TIMESTAMPTZ  NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_terminal_signin_codes_identifier ON terminal_signin_codes (identifier, created_at);
CREATE INDEX IF NOT EXISTS idx_terminal_signin_codes_ip ON terminal_signin_codes (ip_address, created_at);

-- The authenticator secret is now shared by PacketBBS and the terminal server.
UPDATE users_meta SET keyname = 'totp_secret' WHERE keyname = 'packet_bbs_totp_secret';
UPDATE users_meta SET keyname = 'totp_pending_secret' WHERE keyname = 'packet_bbs_totp_pending_secret';
