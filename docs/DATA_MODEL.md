# Data Model

This document describes the key database tables and their conceptual relationships. It is a mental model for developers, not a full schema reference — see `database/migrations/` for authoritative column definitions.

---

## Table of Contents

1. [Core Message Tables](#core-message-tables)
2. [User Tables](#user-tables)
3. [FTN Network Tables](#ftn-network-tables)
4. [Real-Time Tables](#real-time-tables)
5. [Supporting Tables](#supporting-tables)
6. [Entity Relationship Overview](#entity-relationship-overview)

---

## Core Message Tables

### `echomail`

The central table. Stores every public FTN message received or posted.

| Column | Notes |
|--------|-------|
| `id` | Primary key |
| `echoarea_id` | FK → `echoareas.id` |
| `from_name` | Sender's display name (FTN real name) |
| `from_address` | Sender's FTN address (zone:net/node.point) |
| `to_name` | Addressee (usually `All` for public posts) |
| `subject` | Message subject line |
| `body` | Full message text |
| `date_written` | Timestamp from the FTN packet header (unreliable — sender's clock) |
| `date_received` | Server-side timestamp set at import (`NOW() AT TIME ZONE 'UTC'`) — always reliable |
| `message_id` | The FTN `@MSGID` kludge value; used for deduplication and threading |
| `reply_to_id` | FK → `echomail.id`; self-referential parent for thread walks |
| `kludge_lines` | Raw kludge lines from the original packet (includes `CHRS`, `TZUTC`, etc.) |
| `message_charset` | Normalized charset for encoding/decoding (e.g. `CP437`, `UTF-8`) |
| `art_format` | Set when the message is ANSI, Sixel, RIPscrip, etc. |

**Key rule**: prefer `date_received` for display ordering; show `date_written` only as supplementary information (it can be wrong or in the future if the sender's clock is off). Future-dated `date_written` values are suppressed from message list queries until they are no longer in the future.

### `netmail`

Private point-to-point FTN messages. Structure mirrors `echomail` but without an `echoarea_id`, and with a real `to_address` (the recipient's FTN address). Soft-delete is per side (`deleted_by_sender` / `deleted_by_recipient`); read state is per-user in `message_read_status`. Attachments are rows in the `files` table (`message_type = 'netmail'`). **`user_id` is not reliably the mailbox owner** — see [Netmail.md](Netmail.md) for the ownership and visibility rules.

### `echoareas`

One row per echo area (conference/forum).

| Column | Notes |
|--------|-------|
| `id` | Primary key |
| `tag` | Area tag (e.g. `GENERAL`) — case-insensitive in queries |
| `domain` | Network domain (e.g. `fidonet`, `lovlynet`) — allows the same tag in multiple networks |
| `description` | Human-readable area name |
| `is_local` | When true, messages are never forwarded to uplinks |
| `is_active` | Inactive areas are hidden from all queries and API responses |
| `is_sysop_only` | When true, only admin users can see the area |
| `moderator` | FTN address of the area moderator, if any |
| `missing_chrs_charset` | Optional fallback charset used only when inbound FTN messages for this area have no `CHRS` kludge |

The `(tag, domain)` pair is the logical key. Code that looks up areas by tag must also filter by domain when multiple networks are connected.

---

## User Tables

### `users`

| Column | Notes |
|--------|-------|
| `id` | Primary key |
| `username` | Login identifier — unique, case-insensitive |
| `real_name` | FTN display name used in message headers — unique, case-insensitive |
| `password_hash` | bcrypt hash |
| `is_active` | Soft-delete / pending approval flag |
| `is_approved` | Set by admin after registration review |
| `is_admin` | Full sysop access |
| `credit_balance` | Current credit balance (modified only via `user_transactions`) |
| `last_login` | Timestamp of most recent login |
| `referral_code` | For the referral system |

Both `username` and `real_name` are enforced as unique to prevent impersonation. A database trigger fires on insert/update to catch collisions across both columns simultaneously.

### `users_meta`

Key-value store for arbitrary user metadata.

| Column | Notes |
|--------|-------|
| `user_id` | FK → `users.id` |
| `keyname` | String key (e.g. `mcp_serverkey`, `user_settings`) |
| `valname` | String value (may be JSON for structured data) |

Used for: MCP bearer keys, per-user AI and display settings, daily login tracking, and other extensible preferences. Unique index on `(user_id, keyname)`.

### `terminal_signin_codes`

Short-lived emailed codes for terminal server sign-in (`purpose` `login`) and email confirmation (`verify`). Codes and challenges are stored hashed. Requests for unknown accounts are stored too, so send limits apply to them. Rows older than an hour are purged.

The opt-in itself lives in `users_meta`: `terminal_signin_email`, `terminal_totp_enabled`, `terminal_block_plaintext`, and the authenticator secret `totp_secret`, which PacketBBS shares.

### `user_ansi_avatars`

One optional Synchronet-compatible avatar per account. The BIN is glyph and attribute data, not an escape script. See [AnsiAvatars.md](AnsiAvatars.md).

| Column | Notes |
|--------|-------|
| `user_id` | Primary key, FK → `users.id` `ON DELETE CASCADE` |
| `avatar_bin` | `BYTEA`, exactly 120 bytes |
| `updated_at` | `TIMESTAMPTZ`, refreshed on every save |

### `user_transactions`

Append-only credit ledger. Every credit change goes through here via `UserCredit::transact()`. The `users.credit_balance` column is the running total; `user_transactions` is the audit trail.

| Column | Notes |
|--------|-------|
| `user_id` | FK → `users.id` |
| `amount` | Positive for credit, negative for debit |
| `description` | Human-readable reason (e.g. `Daily login bonus`, `Netmail sent`) |
| `created_at` | Transaction timestamp |

---

## FTN Network Tables

### `echoareas`

See [Core Message Tables](#core-message-tables) above.

### `user_echoarea_subscriptions`

Many-to-many join between users and echo areas. Controls which areas appear in a user's message list and which areas the system exports to each uplink.

### `nodelist` / `nodelist_metadata` / `nodelist_flags`

Imported FTN nodelist data. `nodelist` holds one row per node (zone, net, node, point, name, location, sysop, phone, baud, flags). `nodelist_metadata` tracks the import date and nodelist edition. `nodelist_flags` normalizes the per-node capability flags.

### `binkp_session_log`

One row per completed binkp session (inbound or outbound). Records duration, bytes exchanged, files transferred, and outcome. Used by the admin analytics dashboard.

---

## Real-Time Tables

### `sse_events`

The inter-process event bus. Any code can insert a row; BinkStream delivers it to connected browsers. Defined as `UNLOGGED` so inserts are fast — rows are transient delivery state, not persistent data.

| Column | Notes |
|--------|-------|
| `id` | Monotonic sequence — used as the stream cursor |
| `event_type` | String type name (e.g. `chat_message`, `new_echomail`) |
| `payload` | JSONB — fat payload containing all fields needed to render the event |
| `user_id` | FK → `users.id` — if set, only that user receives the event |
| `admin_only` | When true, only admin users receive the event |
| `created_at` | Pruned after one hour by the admin daemon |

See [BinkStreamChannel.md](BinkStreamChannel.md) for the full architecture.

---

## Supporting Tables

| Table | Purpose |
|-------|---------|
| `message_read_status` | Tracks which echomail/netmail messages each user has read |
| `saved_messages` | User-bookmarked messages |
| `shared_messages` | Webshare links for publicly accessible messages (see key columns below) |
| `drafts` | Saved message drafts |
| `address_book` | Per-user FTN address book entries |
| `chat_messages` | Local shoutbox and MRC chat history |
| `mrc_rooms` / `mrc_messages` / `mrc_users` | MRC multi-relay chat state |
| `dosbox_doors` / `door_sessions` | Door game definitions and active session tracking |
| `rlogin_doors` | RLogin door definitions (host/port, rlogin handshake fields, pre-login command, icon/screenshot blobs) — synced into `dosbox_doors` (`door_type='rlogin'`) for shared session tracking |
| `webdoor_sessions` | WebDoor session tokens |
| `fileareas` | File area definitions (tag, domain, description, path) |
| `shared_files` | Files shared via the webshare system |
| `freq_log` / `freq_outbound` | File request (FREQ) history and outbound queue |
| `qwk_conference_state` / `qwk_message_index` | QWK offline mail reader state |
| `interests` / `interest_echoareas` / `user_interest_subscriptions` | Topic-based area groupings |
| `ai_requests` | Per-request AI usage accounting |
| `ai_bots` / `ai_bot_activities` | AI bot definitions and activity log |
| `auto_feed_sources` / `auto_feed_source_echoareas` | Auto Feed source definitions, posting metadata, and target echo area fan-out |
| `packet_bbs_nodes` / `packet_bbs_sessions` | PacketBBS node registrations and radio sessions; `packet_bbs_sessions.session_state` stores flexible JSON command context such as current area, current message, and guided-flow state |
| `meshcore_contacts` | MeshCore companion contact list; rows are created by the bridge or pre-registered by users; `pub_key_full` is unique when known (partial unique index); `user_id` links to the owning BBS user |
| `meshcore_device_commands` | Queue of pending commands to be executed on a MeshCore radio by the bridge (e.g. `remove_contact`); populated on contact deletion; bridge polls and ACKs each row |
| `bulletins` / `bulletin_reads` | Sysop bulletin board |
| `bbs_directory` | Network BBS directory populated by echomail robots |
| `gateway_tokens` | SSO tokens for external service authentication |
| `password_reset_tokens` | Time-limited password reset tokens |
| `activity_categories` / `activity_types` / `user_activity_log` | User activity analytics |
| `pending_users` | Registration requests awaiting approval; retained after approval/rejection for history. `risk_score` / `risk_flags` (JSONB) / `screening_forced_review` hold the registration-screening result |
| `registration_attempts` | Per-IP registration attempt log used for rate limiting and the screening velocity signal |
| `auth_login_attempts` | Failed interactive-login log for the shared `POST /api/auth/login` throttle (`BinktermPHP\Security\LoginThrottle`). One row per real failed credential attempt; two rolling-window counters keyed on the normalized username (`identifier_key`) and the resolved client IP (`ip_key`). `success` flips to TRUE when a later successful login for that identifier retires its rows from the username counter — the IP counter ignores the flag. No password or request payload is stored; rows are cleaned after 1h |
| `tor_exit_nodes` | Cached Tor exit node IPs for the registration-screening Tor signal; refreshed every 6h by `binkp_scheduler.php` via `scripts/update_tor_exit_list.php` |
| `known_attacker_ips` | Cached [NetAPI](https://netapi.com/compromised-ips/) attacker IPs for the registration-screening `known_attacker` signal; refreshed every 6h by `binkp_scheduler.php` via `scripts/update_known_attacker_list.php` |
| `disposable_email_domains` | Cached disposable/throwaway email provider domains for the registration-screening `disposable_email` signal; refreshed every 24h by `binkp_scheduler.php` via `scripts/update_disposable_email_list.php` |
| `screening_list_refresh` | Last-run/status tracking for screening cache-list refresh jobs, so the scheduler can gate them to a fixed interval |

---

### `shared_messages`

| Column | Type | Description |
|--------|------|-------------|
| `share_key` | `TEXT` | 32-char hex identifier, used in `/shared/{shareKey}` URLs |
| `message_id` / `message_type` | `INTEGER` / `TEXT` | References the shared echomail or netmail row |
| `shared_by_user_id` | `INTEGER` | FK → `users.id` |
| `area_identifier` | `TEXT` | Echoarea tag (used in friendly-URL slugs) |
| `slug` | `TEXT` | Human-readable URL slug (e.g. `hello-world`) |
| `og_image_path` | `TEXT` | Absolute filesystem path to the uploaded OG preview image |
| `og_image_slug` | `TEXT` | Filename with extension (e.g. `abc123….jpg`); used as the URL parameter for `/shared-image/{og_image_slug}` |
| `ai_og_summary` | `TEXT` | AI-generated summary injected into `og:description` |
| `is_active` | `BOOLEAN` | Whether the share link is live |
| `is_public` | `BOOLEAN` | Whether anyone can view without authentication |
| `expires_at` | `TIMESTAMPTZ` | Optional expiry; `NULL` means never expires |
| `access_count` | `INTEGER` | Running count of page views |

The `og_image_slug` is stored as the basename of `og_image_path` and is the canonical URL parameter for `/shared-image/`. Because it includes the file extension, social media crawlers can infer the image format from the URL.

### `auto_feed_sources` / `auto_feed_source_echoareas`

`auto_feed_sources` stores the source-level Auto Feed configuration: feed URL, optional display name, source type, poster name, polling state, deduplication marker, and posting counters.

`auto_feed_source_echoareas` is the many-to-many join table that maps one source row to one or more target `echoareas` rows. Auto Feed polls one source row, then fans each newly discovered article out to every linked target area.

### `reaction_types` / `reaction_type_targets` / `reactions` / `reaction_settings` / `reaction_disabled_areas`

Reactions on echomail messages and files (`docs/proposals/Reactions_Proposal.md`, `docs/proposals/EchomailUpvote.md`). Managed by `src/Reactions/ReactionManager.php`.

- `reaction_types`: sysop-managed types (`key` is unique and immutable, plus `label`, `icon`, `sort_order`, `is_active`, `allow_self_react`). The migration seeds a single `upvote` type.
- `reaction_type_targets`: which target types (`echomail`, `file`) each type is valid for; primary key `(reaction_type_id, target_type)`.
- `reactions`: one row per user, target and type; unique on `(user_id, target_type, target_id, reaction_type_id)`. `target_id` is a local `echomail.id` or `files.id` with no foreign key because it is polymorphic.
- `reaction_settings`: key/value feature settings (`enabled`, `echomail_enabled`, `file_enabled`, `max_age_days`; 0 means unlimited).
- `reaction_disabled_areas`: echo areas where reactions are disabled; FK to `echoareas` (`ON DELETE CASCADE`).

Because `reactions.target_id` is polymorphic, deleting an echomail message or file does not cascade to its reactions.

### `nntp_article_numbers` / `nntp_area_watermark`

Per-echoarea NNTP article numbering for the NNTP server (`docs/NNTP.md`). NNTP
requires per-group article numbers that are dense and never reused within a group
(RFC 3977); `echomail.id` is a single sequence shared across all areas and cannot
provide that.

`nntp_article_numbers`:

| Column | Type | Description |
|--------|------|-------------|
| `echoarea_id` | `INTEGER` | FK → `echoareas.id` (`ON DELETE CASCADE`) |
| `article_number` | `BIGINT` | The area-local NNTP article number |
| `echomail_id` | `INTEGER` | FK → `echomail.id` (`ON DELETE CASCADE`) |

Primary key `(echoarea_id, article_number)`; unique index `(echoarea_id, echomail_id)`.

`nntp_area_watermark`:

| Column | Type | Description |
|--------|------|-------------|
| `echoarea_id` | `INTEGER` | PK, FK → `echoareas.id` (`ON DELETE CASCADE`) |
| `last_article_number` | `BIGINT` | Highest article number ever allocated in the area |

Numbers are allocated lazily by the NNTP daemon (`src/Nntp/NntpArticleNumbers.php`)
the first time an area is read, in `echomail.id` order. `last_article_number` only
ever increases, so when an `echomail` row is pruned its mapping row is removed
(cascade) but the number is retired — never reissued.

## Entity Relationship Overview

```
users ──────────────────────────────────────────────────────────────┐
  │                                                                  │
  ├── users_meta (key-value preferences and secrets)                 │
  │                                                                  │
  ├── user_ansi_avatars (one 120-byte BIN per account)               │
  │                                                                  │
  ├── user_transactions (credit ledger)                              │
  │                                                                  │
  ├── user_echoarea_subscriptions ──── echoareas                     │
  │                                        │                         │
  │                                        └── echomail ─────────────┤
  │                                                │                 │
  │                                                └── (reply_to_id) │
  │                                                    (self-ref)    │
  ├── netmail (to/from users or FTN addresses)                       │
  │                                                                  │
  ├── message_read_status (echomail + netmail)                       │
  │                                                                  │
  ├── saved_messages                                                 │
  │                                                                  │
  ├── door_sessions ──── dosbox_doors                                │
  │                                                                  │
  ├── meshcore_contacts (user_id optional; bridge_node_id → packet_bbs_nodes)
  │                                                                  │
  └── ai_requests                                                    │
                                                                     │
sse_events (user_id optional FK → users) ───────────────────────────┘
nodelist (imported FTN network directory, no FK to users)
binkp.json (FTN uplink configuration — stored as JSON, not in the database)
```

The most important relationship for day-to-day development is `users → user_echoarea_subscriptions → echoareas → echomail`. Almost every message-related query joins these four tables.
