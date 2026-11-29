-- Migration: 20261129005009 - add reactions
-- Created: 2026-11-29 00:50:09 UTC

CREATE TABLE IF NOT EXISTS reaction_types (
    id SERIAL PRIMARY KEY,
    key VARCHAR(32) NOT NULL UNIQUE,
    label VARCHAR(64) NOT NULL,
    icon VARCHAR(64) NOT NULL DEFAULT 'fa-thumbs-up',
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    allow_self_react BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
    updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC')
);

CREATE TABLE IF NOT EXISTS reaction_type_targets (
    reaction_type_id INTEGER NOT NULL REFERENCES reaction_types(id) ON DELETE CASCADE,
    target_type VARCHAR(16) NOT NULL CHECK (target_type IN ('echomail', 'file')),
    PRIMARY KEY (reaction_type_id, target_type)
);

CREATE TABLE IF NOT EXISTS reactions (
    id SERIAL PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    target_type VARCHAR(16) NOT NULL CHECK (target_type IN ('echomail', 'file')),
    target_id INTEGER NOT NULL,
    reaction_type_id INTEGER NOT NULL REFERENCES reaction_types(id) ON DELETE CASCADE,
    created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),
    UNIQUE (user_id, target_type, target_id, reaction_type_id)
);

CREATE INDEX IF NOT EXISTS idx_reactions_target ON reactions (target_type, target_id);
CREATE INDEX IF NOT EXISTS idx_reactions_type ON reactions (reaction_type_id);
CREATE INDEX IF NOT EXISTS idx_reactions_user_created ON reactions (user_id, created_at);

CREATE TABLE IF NOT EXISTS reaction_settings (
    key VARCHAR(64) PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS reaction_disabled_areas (
    echoarea_id INTEGER PRIMARY KEY REFERENCES echoareas(id) ON DELETE CASCADE
);

INSERT INTO reaction_types (key, label, icon, sort_order, is_active, allow_self_react)
VALUES ('upvote', 'Upvote', 'fa-thumbs-up', 0, TRUE, FALSE)
ON CONFLICT (key) DO NOTHING;

INSERT INTO reaction_type_targets (reaction_type_id, target_type)
SELECT id, t.target_type
FROM reaction_types, (VALUES ('echomail'), ('file')) AS t(target_type)
WHERE key = 'upvote'
ON CONFLICT DO NOTHING;
