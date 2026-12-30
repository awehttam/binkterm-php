# Command Line Scripts

BinktermPHP includes a full suite of CLI tools for managing your system from the terminal.

## Table of Contents

- [Message Posting Tool](#message-posting-tool)
- [PGP Lookup Tool](#pgp-lookup-tool)
- [Weather Report Generator](#weather-report-generator)
- [New Files Report](#new-files-report)
- [Echomail Traffic Report](#echomail-traffic-report)
- [Activity Digest Generator](#activity-digest-generator)
- [Activity Report Sender](#activity-report-sender)
- [Echomail Maintenance Utility](#echomail-maintenance-utility)
- [Subscribe Users to Echo Areas](#subscribe-users-to-echo-areas)
- [Move Messages Between Echo Areas](#move-messages-between-echo-areas)
- [User Management Tool](#user-management-tool)
- [Binkp Server Management](#binkp-server-management)
- [Packet Processing](#packet-processing)
- [Admin Daemon](#admin-daemon)
- [Admin Client](#admin-client)
- [Nodelist Updates](#nodelist-updates)
- [Registration Screening](#registration-screening)
- [Geocoding](#geocoding)
- [Database Backup](#database-backup)
- [Crashmail Poll](#crashmail-poll)
- [FREQ File Pickup](#freq-file-pickup)
- [Outbound FREQ (File Request)](#outbound-freq-file-request)
- [Echomail Robots](#echomail-robots)
- [Create Translation Catalog](#create-translation-catalog)
- [Generate Ad](#generate-ad)
- [Log Rotate](#log-rotate)
- [Post Ad](#post-ad)
- [Post File to File Area](#post-file-to-file-area)
- [Re-Hatch File to Outbound](#re-hatch-file-to-outbound)
- [NNTP Server Daemon](#nntp-server-daemon)
- [Restart Daemons](#restart-daemons)
- [RAM Usage Report](#ram-usage-report)
- [Who](#who)
- [Fix Date Received](#fix-date-received)
- [Rebuild Echomail Message Text](#rebuild-echomail-message-text)
- [Auto Feed Poster](#auto-feed-poster)
- [Import BBS List](#import-bbs-list)
- [RLogin Synchronet Service Client](#rlogin-synchronet-service-client)
- [Door Data Sync](#door-data-sync)
- [Door User Setup](#door-user-setup)

## Message Posting Tool
Post netmail or echomail from command line:

```bash
# Send netmail
php scripts/post_message.php --type=netmail \
  --from=1:153/149.500 --from-name="John Doe" \
  --to=1:153/149 --to-name="Jane Smith" \
  --subject="Test Message" \
  --text="Hello, this is a test!"

# Post to echomail
php scripts/post_message.php --type=echomail \
  --from=1:153/149.500 --from-name="John Doe" \
  --echoarea=GENERAL --subject="Discussion Topic" \
  --file=message.txt

# List available users and echo areas
php scripts/post_message.php --list-users
php scripts/post_message.php --list-areas
```

## PGP Lookup Tool
Perform the same destination-aware PGP lookup used by netmail compose. The script reports whether the lookup is local or remote, and for remote lookups it prints the exact `/pks/lookup` URL queried.

```bash
# Local lookup (blank destination address means local delivery)
php scripts/pgp.lookup.php sysop

# Remote candidate listing for a specific FTN destination
php scripts/pgp.lookup.php alice@example.com --address=2:280/555

# Fetch one armored key instead of listing candidates
php scripts/pgp.lookup.php 0123456789ABCDEF0123456789ABCDEF01234567 --address=2:280/555 --get
```

Options:
- `--address=FTN` - Destination FTN address. Blank means local delivery.
- `--get` - Fetch one armored public key instead of listing matches.
- `--help` - Show usage.

## Weather Report Generator
Generate detailed weather forecasts for posting to echomail areas:

```bash
# Generate weather report using configured locations
php scripts/weather_report.php

# Test with demo data (no API key required)
php scripts/weather_report.php --demo

# Post weather report to echomail area
php scripts/weather_report.php --post --areas=WEATHER --user=admin

# Use custom configuration file
php scripts/weather_report.php --config=/path/to/custom/weather.json
```

The weather script is fully configurable via JSON configuration files, supporting any worldwide locations with descriptive forecasts and current conditions. See [docs/Weather.md](Weather.md) for detailed setup instructions and configuration examples.

## New Files Report
Generate a report of recently uploaded or hatched files:

```bash
# Default: last 7 days of approved non-private file uploads and hatches
php scripts/report_newfiles.php

# Custom relative period
php scripts/report_newfiles.php --since=14d

# Explicit date window
php scripts/report_newfiles.php --from=2026-03-01 --to=2026-03-20

# Only include file areas marked public
php scripts/report_newfiles.php --public

# Only include file areas from one domain
php scripts/report_newfiles.php --domain=lovlynet

# Combine public-only and domain filtering
php scripts/report_newfiles.php --public --domain=lovlynet
```

Options:
- `--since=PERIOD` - Relative time window such as `12h`, `7d`, `2w`, `1mo`
- `--days=N` - Shortcut for `--since=Nd`
- `--from=YYYY-MM-DD` - Start date
- `--to=YYYY-MM-DD` - End date (defaults to now when used with `--from`)
- `--public` - Only report files from file areas where `is_public = true`
- `--domain=NAME` - Only report files from file areas in the specified domain
- `--help` - Show usage

## Echomail Traffic Report
Generate a raw traffic report showing how much activity each echo area is getting over the last 30 days by default. The report includes total messages, new threads, replies, per-area averages, and daily totals.

```bash
# Default: last 30 days
php scripts/echomail_stats.php

# Limit to one domain
php scripts/echomail_stats.php --domain=fidonet

# Limit to one echo area
php scripts/echomail_stats.php --area=GENERAL

# Custom window
php scripts/echomail_stats.php --from=2026-03-01 --to=2026-03-31
```

Options:
- `--days=N` - Look back N days (default: `30`)
- `--from=YYYY-MM-DD` - Start date
- `--to=YYYY-MM-DD` - End date (defaults to now when used with `--from`)
- `--domain=NAME` - Only include echo areas in the specified domain
- `--area=TAG` - Only include the specified echo area tag
- `--top=N` - Limit the ranked per-area table to the top N areas (default: `50`)
- `--sort=FIELD` - Sort the per-area table by one of: `msgs` (default), `threads`, `replies`, `actdays`, `msgsday`, `lastmsg`, `size`
- `--help` - Show usage

Unlike `scripts/echomail_summary.php`, this script does not perform any AI analysis or narrative summarization. It prints raw traffic statistics only.

## Activity Digest Generator
Generate a monthly (or custom) digest covering polls, shoutbox, chat, and message activity:

```bash
# Default: last 30 days, ASCII to stdout
php scripts/activity_digest.php

# Custom time range and output file
php scripts/activity_digest.php --from=2026-01-01 --to=2026-01-31 --output=digests/january.txt

# ANSI output for BBS posting
php scripts/activity_digest.php --since=30d --format=ansi --output=digests/last_month.ans
```

## Activity Report Sender
Generate an ANSI digest and send it as netmail to the sysop (weekly by default):

```bash
# Default weekly digest to sysop
php scripts/send_activityreport.php

# Custom range and recipient
php scripts/send_activityreport.php --from=2026-01-01 --to=2026-01-31 --to-name=sysop
```

Weekly cron example:

```bash
0 9 * * 1 /usr/bin/php /path/to/binkterm/scripts/send_activityreport.php --since=7d
```

## Echomail Maintenance Utility
Manage echomail storage by purging old messages based on age or message count limits:

```bash
# Delete messages older than 90 days from all echoes
php scripts/echomail_maintenance.php --echo=all --max-age=90

# Keep only newest 500 messages per echo
php scripts/echomail_maintenance.php --echo=all --max-count=500

# Preview what would be deleted (dry run)
php scripts/echomail_maintenance.php --echo=COOKING --max-age=180 --dry-run

# Combined age and count limits for specific echo
php scripts/echomail_maintenance.php --echo=SYNCDATA --max-age=90 --max-count=2000
```

The maintenance script provides flexible echomail cleanup with age-based deletion, count-based limits, dry-run preview mode, and per-echo or bulk processing. See [scripts/README_echomail_maintenance.md](../scripts/README_echomail_maintenance.md) for detailed documentation, cron job examples, and best practices.

## Subscribe Users to Echo Areas
Forcefully subscribe users to echo areas for important announcements or required areas:

```bash
# List all echo areas with subscriber counts
php scripts/subscribe_users.php list

# Show detailed stats for a specific area
php scripts/subscribe_users.php stats ANNOUNCE@lovlynet

# Subscribe all active users to an area
php scripts/subscribe_users.php all ANNOUNCE@lovlynet

# Subscribe a specific user to an area
php scripts/subscribe_users.php user john GENERAL@fidonet
```

The subscription tool allows administrators to:
- Bulk subscribe all active users to important areas (announcements, general discussion, etc.)
- Subscribe individual users to specific areas
- View subscription statistics and current subscriber lists
- Skip users who are already subscribed (idempotent)
- Mark admin-forced subscriptions with `subscription_type = 'admin'`

This is particularly useful for:
- Ensuring all users see system announcements
- Pre-subscribing new users to recommended areas
- Managing default subscriptions for community areas

## Move Messages Between Echo Areas
Move all messages from one echo area to another for reorganization or consolidation:

```bash
# Move messages by echo area ID
php scripts/move_messages.php --from=15 --to=23

# Move messages by echo tag and domain
php scripts/move_messages.php --from-tag=OLD_ECHO --to-tag=NEW_ECHO --domain=fidonet

# Preview what would be moved (dry run)
php scripts/move_messages.php --from=15 --to=23 --dry-run

# Move messages quietly (suppress output)
php scripts/move_messages.php --from-tag=TEST --to-tag=GENERAL --domain=fsxnet --quiet
```

The move_messages script transfers all messages from a source echo area to a destination area, automatically updating message counts for both areas. This is useful for consolidating duplicate echoes, reorganizing areas, or fixing misrouted messages. The script supports both echo area IDs and tag-based lookups, includes confirmation prompts, and provides dry-run mode for safe previewing.

## User Management Tool
Manage user accounts from the command line:

```bash
# List all active non-admin users
php scripts/user-manager.php list

# List all users including admins and inactive
php scripts/user-manager.php list --show-admin --show-inactive

# Show detailed information for a user
php scripts/user-manager.php show username

# Change a user's password (interactive)
php scripts/user-manager.php passwd username

# Create a new user (interactive)
php scripts/user-manager.php create alice --real-name="Alice Smith" --email=alice@example.com

# Create an admin user with password (non-interactive)
php scripts/user-manager.php create sysop --admin --password=secret123

# Delete a user (requires confirmation)
php scripts/user-manager.php delete testuser --confirm

# Activate or deactivate user accounts
php scripts/user-manager.php activate username
php scripts/user-manager.php deactivate username
```

Options:
- `--password=<pwd>`: Set password non-interactively
- `--real-name=<name>`: Set real name for new users
- `--email=<email>`: Set email for new users
- `--admin`: Create user as administrator
- `--show-admin`: Include admins in user list
- `--show-inactive`: Include inactive users in list
- `--confirm`: Confirm destructive operations
- `--non-interactive`: Don't prompt for input

## Binkp Server Management

The binkp server (`binkp_server.php`) listens for incoming connections from other FTN nodes. When another system wants to send you mail or pick up outbound packets, they connect to your binkp server. This is essential for receiving crashmail (direct delivery) and for other nodes to poll your system.

Polling (`binkp_poll.php`) makes outbound connections to your uplinks to send and receive mail. You can run polling manually or via cron. Polling works on all platforms.

**Note:** The binkp server requires `pcntl_fork()` which is not available on Windows.

### Start Binkp Server
```bash
# Start server in foreground
php scripts/binkp_server.php

# Start as daemon (Unix-like systems)
php scripts/binkp_server.php --daemon

# Custom port and logging
php scripts/binkp_server.php --port=24554 --log-level=DEBUG
```

### Running as a System Service

To run the binkp server automatically on system startup, create a systemd service file:

```bash
sudo nano /etc/systemd/system/binkp.service
```

```ini
[Unit]
Description=BinktermPHP Binkp Server
After=network.target postgresql.service

[Service]
Type=simple
User=yourusername
Group=yourusername
WorkingDirectory=/path/to/binkterm
ExecStart=/usr/bin/php /path/to/binkterm/scripts/binkp_server.php
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Replace `yourusername` with the user account that runs CLI scripts (the same user that owns the `data/outbound` directory).

Enable and start the service:
```bash
sudo systemctl daemon-reload
sudo systemctl enable binkp
sudo systemctl start binkp
sudo systemctl status binkp
```

### Manual Polling
```bash
# Poll specific uplink
php scripts/binkp_poll.php 1:153/149

# Poll all configured uplinks
php scripts/binkp_poll.php --all

# Poll all configured uplinks only if there are packets in the outbound queue
php scripts/binkp_poll.php --all --queued-only

# Test connection without polling
php scripts/binkp_poll.php --test 1:153/149
```

### System Status
```bash
# Show all status information
php scripts/binkp_status.php

# Show specific information
php scripts/binkp_status.php --uplinks
php scripts/binkp_status.php --queues
php scripts/binkp_status.php --config

# JSON output for scripting
php scripts/binkp_status.php --json
```

### Automated Scheduler
The scheduler daemon also refreshes the registration-screening cache lists: the
Tor exit node list and the known attacker list every 6 hours, and the disposable
email domain list every 24 hours. A list is refreshed only when screening and its
signal are enabled in Admin → BBS Settings, at most once per window regardless of
the daemon tick.

```bash
# Start scheduler daemon
php scripts/binkp_scheduler.php --daemon

# Run once and exit
php scripts/binkp_scheduler.php --once

# Show schedule status
php scripts/binkp_scheduler.php --status

# Custom interval to check outgoing queues (seconds)
php scripts/binkp_scheduler.php --interval=120
```

When started at boot, for example from a crontab `@reboot` entry, the scheduler waits for PostgreSQL for up to five minutes if the database is not yet accepting connections. It logs `Database not available yet, waiting for it to start` to `data/logs/binkp_scheduler.log` and exits with an error if the database is still unreachable after that.

### Debug Connection Issues
```bash
# Detailed connection debugging
php scripts/debug_binkp.php 1:153/149
```

### Test Client (Point/Downlink Simulator)
`binkp_test_client.php` connects to a binkp server (typically your own, on `localhost`) as an arbitrary FTN address, for testing hub/point (downlink) support end-to-end without needing a real point system. It authenticates (plaintext or CRAM-MD5, whichever the server offers), receives and dumps anything the server pushes, and can compose and send a test netmail or echomail message.

```bash
# Connect as a registered point, receive/dump whatever's queued for it
php scripts/binkp_test_client.php --host=localhost --address=1:153/149.1 --password=secret

# Force plaintext auth even if the server offers CRAM-MD5 (test the plaintext-fallback path)
php scripts/binkp_test_client.php --host=localhost --address=1:153/149.1 --password=secret --no-cram

# Compose and send a test netmail as the point
php scripts/binkp_test_client.php --host=localhost --address=1:153/149.1 --password=secret \
    --compose-netmail --to=1:1/1 --subject="Hi" --body="Test from a point"

# Compose and send a test echomail post to an area as the point
php scripts/binkp_test_client.php --host=localhost --address=1:153/149.1 --password=secret \
    --compose-echomail --to=1:1/1 --area=GENERAL --subject="Hi" --body="Test post from a point"

# Send an existing .pkt file as-is
php scripts/binkp_test_client.php --host=localhost --address=1:153/149.1 --password=secret --send-file=test.pkt
```

Received files are saved under `data/binkp_test_client/` by default (`--save-dir=PATH` to override); `.pkt` files are dumped (packet header + per-message From/To/Subject/Date/Flags, the same format as the `/binkp` admin Downlink Queue viewer) unless `--no-dump` is given. Run with `--help` for the full flag list.

## Packet Processing
```bash
# Process inbound packets
php scripts/process_packets.php
```

## Re-Hatch File to Outbound
Regenerate TIC file(s) for an existing stored file and queue the file plus TICs
into `data/outbound` for re-sending to the area's uplinks:

```bash
# Re-hatch by file ID
php scripts/file_hatch.php --file-id=123

# Re-hatch by filename and area tag
php scripts/file_hatch.php CHEVY.RIP LVLY_RIPSCRIP --domain=lovlynet

# Allow rehatching a file that is not in approved status
php scripts/file_hatch.php --file-id=123 --allow-nonapproved
```

Notes:

- The script looks up an existing file record and resolves the current stored
  file from disk; it does not re-upload the file.
- It only works for non-local, non-private file areas, because it generates
  outbound TIC files for configured uplinks.
- Generated TIC passwords follow the normal TIC password precedence used by the
  application.
- Output is written to `data/outbound/`, including the file copy and one TIC
  per matching uplink.

By default, leftover unprocessed files in `data/inbound/` are moved to `data/inbound/unprocessed/` after they have been untouched for 24 hours.
Set `BINKP_DELETE_UNPROCESSED_FILES=true` in `.env` to delete those stale files instead.

### Fidonet Bundle Extraction
Fidonet day bundles (e.g., `.su0`, `.mo1`, `.we1`) and legacy archives like `.arc`, `.arj`, `.lzh`, `.rar` may contain `.pkt` files. BinktermPHP will try ZIP first, then fall back to external extractors.

Configure extractors via `.env`:
```bash
ARCMAIL_EXTRACTORS=["7z x -y -o{dest} {archive}","unzip -o {archive} -d {dest}"]
```

Install a compatible extractor (7-Zip recommended) so non-ZIP bundles can be unpacked.

## Admin Daemon
The admin daemon is a lightweight control socket that accepts authenticated commands to run backend tasks from inside the app. It listens on a Unix socket by default (Linux/macOS) and TCP on Windows.

```bash
# Start in foreground (default)
php scripts/admin_daemon.php

# Specify socket and secret
php scripts/admin_daemon.php --socket=unix:///tmp/binkterm_admin.sock --secret=change_me

# Windows example (TCP loopback)
php scripts/admin_daemon.php --socket=tcp://127.0.0.1:9065 --secret=change_me
```

Example usage from PHP:
```php
$client = new \BinktermPHP\Admin\AdminDaemonClient();
$client->processPackets();
$client->binkPoll('1:153/149');
```

Command line client:
```bash
php scripts/admin_client.php process-packets
php scripts/admin_client.php binkp-poll 1:153/149
```

Environment options:
- `ADMIN_DAEMON_SOCKET`: `unix:///path.sock` or `tcp://127.0.0.1:PORT`
- `ADMIN_DAEMON_SOCKET_PERMS`: Unix socket permissions (octal, e.g. `0660`)
- `ADMIN_DAEMON_SECRET`: Shared secret required on connect
- `ADMIN_DAEMON_PID_FILE`: Optional PID file location

## Nodelist Updates

> **Note:** The recommended method for updating nodelists is through file area rules combined with the `import_nodelist` tool, which processes nodelists received via TIC file distribution. `update_nodelists.php` is an alternative for sysops who prefer to pull nodelists directly from URL feeds.

Downloads and imports nodelists from configured URL sources.

### Configuration
Create `config/nodelists.json` (or run the script once to generate an example):

```json
{
    "sources": [
        {
            "name": "FidoNet",
            "domain": "fidonet",
            "url": "https://example.com/NODELIST.Z|DAY|",
            "enabled": true
        },
        {
            "name": "FSXNet",
            "domain": "fsxnet",
            "url": "https://bbs.nz/fsxnet/FSXNET.ZIP",
            "enabled": true
        }
    ],
    "settings": {
        "keep_downloads": 3,
        "timeout": 300,
        "user_agent": "BinktermPHP Nodelist Updater"
    }
}
```

### URL Macros
URLs support date macros for dynamic nodelist filenames:

| Macro | Description | Example |
|-------|-------------|---------|
| `\|DAY\|` | Day of year (1-366) | 23 |
| `\|YEAR\|` | 4-digit year | 2026 |
| `\|YY\|` | 2-digit year | 26 |
| `\|MONTH\|` | 2-digit month | 01 |
| `\|DATE\|` | 2-digit day of month | 22 |

Example: `https://example.com/NODELIST.Z|DAY|` becomes `NODELIST.Z23` on day 23.

### Usage
```bash
# Run nodelist update (downloads and imports all enabled sources)
php scripts/update_nodelists.php

# Quiet mode (for cron jobs)
php scripts/update_nodelists.php --quiet

# Force update even if recently updated
php scripts/update_nodelists.php --force

# Show help and available macros
php scripts/update_nodelists.php --help
```

## Registration Screening

### Update Tor Exit Node List

Downloads the Tor Project bulk exit list and refreshes the `tor_exit_nodes`
cache table used by the registration screening feature. Exit nodes not present
in the current download are pruned. `binkp_scheduler.php` runs this automatically
— immediately when it first finds the cache empty, then every 6 hours — so
running it by hand is only needed to force an out-of-cycle refresh.

```bash
php scripts/update_tor_exit_list.php
php scripts/update_tor_exit_list.php --verbose
```

Set `TOR_EXIT_LIST_URL` in `.env` to override the download source, and
`SCREENING_TOR_REFRESH_HOURS` to change the scheduler refresh interval.

### Update Known Attacker List

Downloads [NetAPI's compromised IP list](https://netapi.com/compromised-ips/)
(CC BY 4.0) and refreshes the `known_attacker_ips` cache table used by the
registration screening feature's `known_attacker` signal. When that signal is
enabled, `binkp_scheduler.php` runs this automatically, immediately when it finds
the cache empty and then every 6 hours.

```bash
php scripts/update_known_attacker_list.php
php scripts/update_known_attacker_list.php --verbose
```

Set `KNOWN_ATTACKER_LIST_URL` in `.env` to override the download source, and
`SCREENING_ATTACKER_REFRESH_HOURS` to change the scheduler refresh interval.

### Update Disposable Email Domain List

Downloads a disposable / throwaway email provider domain list and refreshes the
`disposable_email_domains` cache table used by the registration screening
feature's `disposable_email` signal. Domains not present in the current download
are pruned. Like the Tor list, `binkp_scheduler.php` runs this automatically —
immediately when it first finds the cache empty, then every 24 hours — so
running it by hand is only needed to force an out-of-cycle refresh.

```bash
php scripts/update_disposable_email_list.php
php scripts/update_disposable_email_list.php --verbose
```

The default source is the community-maintained
[`disposable-email-domains`](https://github.com/disposable-email-domains/disposable-email-domains)
blocklist. Set `DISPOSABLE_EMAIL_LIST_URL` in `.env` to override it, and
`SCREENING_DISPOSABLE_REFRESH_HOURS` to change the scheduler refresh interval.

## Geocoding

Both the BBS Directory and the Nodelist map use coordinates resolved from location strings via the [Nominatim](https://nominatim.openstreetmap.org/) geocoding API. Results are permanently cached in the `geocode_cache` table, so a given location string is only ever looked up once regardless of which script processed it first.

The Nominatim API is rate-limited to **one request per second**. Scripts enforce this automatically.

Environment variables (all optional):

| Variable | Default | Description |
|---|---|---|
| `BBS_DIRECTORY_GEOCODING_ENABLED` | `true` | Set to `false` to disable all geocoding |
| `BBS_DIRECTORY_GEOCODER_EMAIL` | _(none)_ | Contact email sent in API requests (good practice) |
| `BBS_DIRECTORY_GEOCODER_URL` | Nominatim endpoint | Override with a self-hosted instance |
| `BBS_DIRECTORY_GEOCODER_USER_AGENT` | Auto-generated | Custom `User-Agent` header |

### Geocode Nodelist

Populates `latitude`/`longitude` on nodelist entries that have a `location` field but no coordinates yet.

```bash
# Geocode all pending nodelist entries
php scripts/geocode_nodelist.php

# Limit to 100 entries per run (good for cron)
php scripts/geocode_nodelist.php --limit=100

# Re-geocode entries that already have coordinates
php scripts/geocode_nodelist.php --force

# Preview without writing changes
php scripts/geocode_nodelist.php --dry-run
```

Options:
- `--limit=N` — Process at most N nodes (default: all pending)
- `--force` — Re-geocode nodes that already have coordinates
- `--dry-run` — Show what would be processed without making changes

Cron example (nightly, 100 nodes at a time):

```
0 3 * * * /usr/bin/php /path/to/binkterm/scripts/geocode_nodelist.php --limit=100
```

### Geocode BBS Directory

Backfills coordinates for BBS Directory entries that have a location set but no coordinates.

```bash
# Geocode all pending BBS directory entries
php scripts/geocode_bbs_directory.php

# Limit to N entries
php scripts/geocode_bbs_directory.php --limit=50

# Preview without writing changes
php scripts/geocode_bbs_directory.php --dry-run
```

Options:
- `--limit=N` — Process at most N entries
- `--dry-run` — Show how many rows would be updated without writing changes

## Database Backup

Creates PostgreSQL database backups using `pg_dump` with connection settings from `.env`. Backups are saved to the `backups/` directory with a timestamp in the filename.

```bash
# Default SQL backup
php scripts/backup_database.php

# Custom format with compression
php scripts/backup_database.php --format=custom --compress

# Clean up backups older than 14 days
php scripts/backup_database.php --cleanup=14

# Quiet mode for cron
php scripts/backup_database.php --quiet
```

Options:
- `--format=TYPE` — Backup format: `sql`, `custom`, or `tar` (default: `sql`)
- `--compress` — Enable compression
- `--cleanup=DAYS` — Delete backups older than X days (default: 30)
- `--quiet` — Suppress output except errors

## Crashmail Poll

Processes the crashmail queue, attempting direct delivery of messages marked with the crash attribute.

```bash
# Process crashmail queue
php scripts/crashmail_poll.php

# Limit items processed
php scripts/crashmail_poll.php --limit=5

# Preview without delivering
php scripts/crashmail_poll.php --dry-run --verbose
```

Options:
- `--limit=N` — Maximum items to process (default: 10)
- `--verbose` — Show detailed output
- `--dry-run` — Check queue without attempting delivery

## FREQ File Pickup

Use this script when you have sent a FREQ request to a remote node that cannot
reach you via crashmail. The remote system queues the requested files for you;
run this script to connect outbound and collect them.

```bash
# Basic pickup — hostname resolved from nodelist
php scripts/freq_pickup.php 1:123/456

# Specify hostname manually
php scripts/freq_pickup.php 1:123/456 --hostname=bbs.example.com

# Custom port and session password
php scripts/freq_pickup.php 1:123/456 --hostname=bbs.example.com --port=24554 --password=secret

# Verbose debug output
php scripts/freq_pickup.php 1:123/456 --log-level=DEBUG
```

By FTN convention, FREQ pickup connects anonymously by default, even if the address matches one of our configured uplinks — no uplink/hub-node session password or CRAM-MD5 is used automatically. Pass `--authenticated` to opt into that uplink's real session credentials for this run, or set `FREQ_AUTHENTICATE_UPLINKS=true` in `.env` to make that the default (see [docs/FREQ.md](FREQ.md#configuration-reference)); `--anonymous` forces an anonymous session regardless of that setting.

Options:
- `--hostname=HOST` — Hostname or IP to connect to (auto-resolved from nodelist if omitted)
- `--port=PORT` — Port number (default: `24554`)
- `--password=PASS` — Session password
- `--authenticated` — Use the configured uplink's real session password/CRAM-MD5 when the address matches one of our uplinks, instead of connecting anonymously. Overrides `FREQ_AUTHENTICATE_UPLINKS` for this run
- `--anonymous` — Force an anonymous session even if `FREQ_AUTHENTICATE_UPLINKS=true`
- `--log-level=LVL` — `DEBUG`, `INFO`, `WARNING`, or `ERROR` (default: `INFO`)

The script resolves your local address from the same network as the destination
so the remote system recognises you by the correct AKA. Any outbound packets
queued for that node are also sent during the session.

## Outbound FREQ (File Request)

Requests one or more files from a remote binkp node. The target may be given as
an FTN address (`227:1/200` or `227:1/200@fidonet`), resolved via the nodelist/
binkp_zone DNS as usual, **or** as a plain internet hostname/IP
(`bbs.example.com` or `bbs.example.com:24554`) to connect to directly — useful
for a node with no nodelist/binkp_zone entry (e.g. a `PVT`-flagged node whose
hostname was given to you out-of-band). When a hostname is used instead of an
FTN address, that hostname string is also used as the tracking key for routing
the response file back to the requesting user.

Two modes are supported:

- **Default (.req file)** — builds a Bark-style `.req` file (FTS-0008) and
  sends it to the remote node as a regular file transfer. The remote FREQ
  handler processes the request and sends the files back, either in the same
  session or the next time it connects. Use this with any FTN node.
- **-g (M_GET / live-session)** — sends binkp `M_GET` commands during the
  active session (FSP-1011). The remote must support binkp M_GET FREQ natively.
  Use this when connecting to another BinktermPHP node or a known-compatible
  system.

Received files that are not FidoNet infrastructure files (`.pkt`, `.tic`,
day-of-week bundles, etc.) are stored in the specified user's private file area
under the **FREQ Responses** (`incoming`) subfolder. Infrastructure files are
left in `data/inbound/` for `process_packets` to handle.

```bash
# Request a file by magic name (default .req mode)
php scripts/freq_getfile.php 227:1/200@fidonet ALLFILES

# Request multiple files
php scripts/freq_getfile.php 1:123/456 ALLFILES FILES

# Store received files for a specific user
php scripts/freq_getfile.php --user=john 1:123/456 ALLFILES

# Use a session password
php scripts/freq_getfile.php --password=SECRET 1:123/456 MYFILE.ZIP

# Use binkp M_GET (live-session FREQ)
php scripts/freq_getfile.php -g 1:123/456 ALLFILES

# Override hostname and port
php scripts/freq_getfile.php --hostname=bbs.example.com --port=24554 1:123/456 ALLFILES

# Connect directly by hostname, no FTN address needed
php scripts/freq_getfile.php bbs.example.com ALLFILES
php scripts/freq_getfile.php bbs.example.com:24554 ALLFILES
```

Options:
- `-g` — Use binkp M_GET (live-session FREQ) instead of `.req` file
- `--user=USERNAME` — Store received files for this user (default: first admin)
- `--password=PASS` — Area password sent with the request
- `--hostname=HOST` — Override hostname (skip nodelist/DNS lookup)
- `--port=PORT` — Override port (default: `24554`)
- `--log-level=LVL` — `DEBUG`, `INFO`, `WARNING`, or `ERROR` (default: `INFO`)
- `--log-file=FILE` — Log file path (default: `data/logs/freq_getfile.log`)
- `--no-console` — Suppress console output

## Echomail Robots

Runs the echomail robot processors — a rule-based framework that watches echo areas for matching messages and dispatches them to configured processors.

```bash
# Run all active robots
php scripts/echomail_robots.php

# Run a specific robot by ID
php scripts/echomail_robots.php --robot-id=3

# Preview without making changes
php scripts/echomail_robots.php --dry-run

# Debug message parsing
php scripts/echomail_robots.php --debug
```

See [docs/Robots.md](Robots.md) for information on creating custom processors.

## Create Translation Catalog

Generates i18n translation catalogs for new locales using AI (Claude or OpenAI). Translates from the `en` baseline catalog.

```bash
# Generate a French translation catalog
php scripts/create_translation_catalog.php fr

# Use a specific model
php scripts/create_translation_catalog.php fr --model=claude-sonnet-4-6

# Set batch size for large catalogs
php scripts/create_translation_catalog.php de --batch-size=50
```

## Generate Ad

Generates ANSI advertisement art from current system settings (BBS name, node address, networks, etc.).

```bash
# Output ANSI ad to stdout
php scripts/generate_ad.php --stdout

# Save to file
php scripts/generate_ad.php --output=bbs_ads/myad.ans
```

## Log Rotate

Rotates and archives log files in `data/logs/`, keeping a configurable number of
old logs. Each rotated generation is copied aside, the active log is truncated in
place (so long-running daemons keep writing to the same file — no restart needed),
and the copy is gzip-compressed into `data/logs/old/<name>.<N>.gz` (`.0` is newest).

```bash
# Rotate every log, keep 10 most recent generations
php scripts/logrotate.php

# Keep only 5 generations
php scripts/logrotate.php --keep=5

# Only rotate a log that has actually grown past 10 MB. Safe to run often
# (e.g. hourly) because smaller logs are left untouched.
php scripts/logrotate.php --keep=5 --max-size=10M

# Preview without touching anything
php scripts/logrotate.php --dry-run
```

| Option | Default | Description |
| --- | --- | --- |
| `--keep=N` | `10` | Compressed generations to retain per log. Lowering it between runs prunes the now-excess generations on the next run. |
| `--max-size=SIZE` | *(unset — rotate every log)* | Only rotate a `*.log` at least this large. Plain bytes or a `K`/`M`/`G` suffix (e.g. `10M`). Use this when scheduling the job frequently. |
| `--logs-dir=PATH` | `data/logs` | Directory to rotate; compressed generations still go in `PATH/old/`. Mainly for tests. |
| `--dry-run` | off | Print the planned actions without modifying any file. |

The BinkP logs (`binkp_poll.log`, `binkp_server.log`, `binkp_scheduler.log`) are
covered by the `*.log` glob like every other log. `binkp_poll` had previously
reached ~27 MB and `binkp_scheduler` ~16 MB with no rotation scheduled; a
conservative policy for a small BBS is `--keep=5 --max-size=10M` run hourly from
the same crontab that runs `binkp_poll.php`.

## Post Ad

Posts an ANSI advertisement from the `bbs_ads/` directory to an echomail area.

```bash
# Post a random ad
php scripts/post_ad.php --echoarea=BBS_ADS --domain=fidonet

# Post a specific ad file
php scripts/post_ad.php --echoarea=BBS_ADS --domain=fidonet --ad=claudes1.ans --subject="BBS Advertisement"
```

## Post File to File Area

Posts a file into a file area from the command line, following the same path as a web upload: validation, deduplication, storage, and TIC distribution to configured uplinks. TIC generation is skipped automatically for local areas, private areas, and areas with no uplinks configured for their domain.

```bash
# Basic upload
php scripts/post_file.php /path/to/file.zip NEWFILES "Cool new utility"

# Specify domain for a networked area
php scripts/post_file.php /path/to/NODELIST.Z30 NODELIST "Weekly nodelist" --domain=fidonet

# With long description and custom uploader name
php scripts/post_file.php /tmp/tool.zip UTILS "Useful tool" \
    --long-desc="A multi-line description of what this tool does." \
    --user=sysop
```

Arguments:
- `file` — Path to the file to upload
- `area-tag` — Tag of the destination file area (e.g. `NEWFILES`)
- `description` — Short description shown in file listings

Options:
- `--domain=` — Domain of the file area. When omitted, the area is looked up by tag only (use this for local areas).
- `--long-desc=` — Long description appended to the listing
- `--user=` — Username recorded as the uploader (default: `sysop`)

Output indicates how many TIC files were queued for outbound, or why distribution was skipped:

```
File added: ID 42, area NEWFILES
TIC distribution: 2 TIC file(s) queued for outbound
  a3f1c2b0.tic
  d4e9f7a1.tic
```

## NNTP Server Daemon

`scripts/nntp_server.php` serves FTN echoareas as NNTP newsgroups (RFC 3977) to
standard newsreaders. Read-only in this release. Optional daemon — off by default;
enable it in **Admin → NNTP Server** and configure the transport in `.env`
(`NNTP_BIND_HOST`, `NNTP_PORT`, `NNTP_TLS_PORT`, `NNTP_TLS_CERT_PATH`,
`NNTP_TLS_KEY_PATH`). See `docs/NNTP.md`.

```bash
# Foreground (dev): high ports avoid needing privileges for 119/563
php scripts/nntp_server.php --port=1190 --tls-port=5563 --no-console

# Background daemon (Linux; needs pcntl)
php scripts/nntp_server.php --daemon --pid-file=data/run/nntpd.pid

# Probe a running server
php scripts/nntp_test_client.php --host=127.0.0.1 --port=1190 --user=NAME --pass=PW
```

Log: `data/logs/nntpd.log`.

When started at boot, the daemon waits for PostgreSQL for up to five minutes if the database is not yet accepting connections, then exits with an error if it is still unreachable.

## Restart Daemons

Stops and restarts BinktermPHP daemons (admin daemon, scheduler, BinkP server, telnet, SSH, MRC, DOS bridge, Gemini, NNTP). Uses PID files in `data/run/` to manage processes.

```bash
# Restart all services
bash scripts/restart_daemons.sh

# Restart a single service
bash scripts/restart_daemons.sh binkp_server

# Start a single service
bash scripts/restart_daemons.sh --start telnet

# Stop a single service without restarting
bash scripts/restart_daemons.sh --stop mrc

# List available services
bash scripts/restart_daemons.sh --list
```

## RAM Usage Report

Reports the resident set size (RSS / physical RAM) of all services required to run BinktermPHP: web servers, PHP-FPM, PostgreSQL, and all BinktermPHP daemons.

```bash
# Human-readable table
bash scripts/ram_usage.sh

# JSON output (for monitoring tools / jq)
bash scripts/ram_usage.sh --json
```

Example output:

```
| Service                         | Procs  |   RSS KB |   RSS MB |
| ------------------------------- | ------ | -------- | -------- |
| Apache (httpd)                  |      5 |    82340 |     80.4 |
| Caddy                           |      1 |    24680 |     24.1 |
| php-fpm                         |      4 |    91200 |     89.1 |
| PostgreSQL (postgres)           |      7 |   112640 |    110.0 |
| admin_daemon                    |      1 |    18240 |     17.8 |
| binkp_server                    |      1 |    21880 |     21.4 |
| binkp_scheduler                 |      1 |    17640 |     17.2 |
| mrc_daemon                      |      - |        - |        - |
| gemini_daemon                   |      - |        - |        - |
| nntp_daemon                     |      - |        - |        - |
| telnetd                         |      1 |    18920 |     18.5 |
| **TOTAL**                       |        |   387660 |    378.6 |
```

Services that are not running are shown with `-` rather than an error. The script reads `/proc/<pid>/status` directly for accurate RSS values.

## Binktop

Shows a live, terminal-sized dashboard similar to `top` for a BinktermPHP host. The screen is refreshed on a timer and is laid out to fit the current terminal window.

The dashboard includes:

- a compact three-line system header
- current users from `user_sessions`
- daemon status in a dense two-column layout with colorized running/stopped state
- per-daemon RSS plus a daemon total RSS line
- active door sessions
- queue and PostgreSQL totals folded into the header summary

Header notes:

- `users:N` is the total number of online identities shown in the user list
- `sess:U/G` means `logged-in users / guest users`
- `pg:T (Aa/Ii)` means `T` total PostgreSQL connections, `A` active, `I` idle

Additional daemon/process rows are included for common host services when detected:

- `postgres`
- `httpd`
- `apache2`
- `php-fpm`
- `php-fpm:*` for versioned `php-fpm:` worker processes

```bash
# Live dashboard (refreshes every 2 seconds by default)
php scripts/binktop.php

# Refresh every second
php scripts/binktop.php --interval=1

# Show a single snapshot and exit
php scripts/binktop.php --once

# Use a longer online-user window
php scripts/binktop.php --minutes=30

# JSON output for monitoring or jq
php scripts/binktop.php --json
```

Options:
- `--interval=N` — Refresh interval in seconds for the live dashboard (default: `2`)
- `--minutes=N` — Consider users online if active within the last N minutes (default: `15`)
- `--once` — Render one screen and exit instead of continuously refreshing
- `--json` — Return a machine-readable snapshot instead of the live dashboard
- `--help` — Show usage

On Linux and other `/proc`-based systems, `binktop.php` also shows load average and system RAM totals. On Windows, those fields degrade gracefully when equivalent metrics are not available.

RAM and disk usage in the header are shown in compact `used / total UNIT` form to conserve screen width, for example `ram: 1.4 / 3.8 GB`.

## Who

Shows currently active users — those who have been active within the last N minutes.

```bash
# Show users active in the last 15 minutes (default)
php scripts/who.php

# Custom time window
php scripts/who.php --minutes=30
```

## Fix Date Received

Sets `date_received = date_written` for echomail messages in one or more echo areas. Useful after a `%RESCAN` import where all messages land with the same `date_received` (the import timestamp) instead of their original send date, which causes the entire rescan to appear as a single burst of new messages.

Only rows where `date_written` is non-NULL and not in the future are updated. Rows that already have matching values are skipped.

```bash
# Fix a single area by numeric id
php scripts/fix_date_received.php 42

# Fix multiple areas by id
php scripts/fix_date_received.php 42 43 57

# Fix all areas in a domain
php scripts/fix_date_received.php --domain fidonet

# Fix areas across multiple domains
php scripts/fix_date_received.php --domain fidonet araknet

# Fix by tag across all domains (use when the tag is unique)
php scripts/fix_date_received.php --tag FIDONEWS

# Fix multiple tags
php scripts/fix_date_received.php --tag FIDONEWS COOKING SPORTS

# Fix a specific tag in a specific domain (when the same tag exists in multiple domains)
php scripts/fix_date_received.php --tag GENERAL --domain fidonet

# Fix every echo area on the system
php scripts/fix_date_received.php --all

# Preview changes without writing (combine with any selector)
php scripts/fix_date_received.php --dry-run --domain fidonet
php scripts/fix_date_received.php --dry-run --tag GENERAL --domain fidonet
```

Options:
- `--domain <name>` — Filter by domain (repeatable). Applied alone, selects all areas in that domain.
- `--tag <tag>` — Filter by tag (repeatable). Applied alone, selects that tag across all domains.
- `--domain` and `--tag` combined — selects only areas matching both filters (intersection).
- `--all` — Apply to every echo area on the system.
- `--dry-run` — Show how many rows would be updated without making any changes.

## Rebuild Echomail Message Text

Re-decodes `echomail.message_text` from `raw_message_bytes` for one echo area or one network domain. The script prefers the message's `CHRS` kludge when present; otherwise it uses the echo area's **Missing CHRS Charset**, then the network-level fallback, then the stored `message_charset`. You can also force a charset explicitly.

```bash
# Rebuild all echomail in one network using configured CHRS fallbacks
php scripts/rebuild_echomail_message_text.php --domain=fidonet

# Rebuild one area, inferring the domain from TAG@domain
php scripts/rebuild_echomail_message_text.php --echoarea=GENERAL@fidonet

# Preview changes without writing
php scripts/rebuild_echomail_message_text.php --domain=fidonet --dry-run

# Force one charset for the selected rows
php scripts/rebuild_echomail_message_text.php --echoarea=GENERAL@fidonet --charset=CP850
```

Options:
- `--domain=<name>` — Limit to one network domain.
- `--echoarea=<TAG[@domain]>` — Limit to one echo area tag, optionally with its domain.
- `--charset=<charset>` — Force one charset for all matched rows.
- `--dry-run` — Show what would change without writing.
- `--help` — Show usage information.

## Import BBS List

Imports a BBS list from a ZIP archive containing `bbslist.csv` into the BBS Directory. Entries are upserted by name (case-insensitive); no deletions are performed.

### Download and Import the Monthly Telnet BBS Guide

`dlimport_bbslist.php` downloads the current monthly Telnet BBS Guide archive from `https://www.telnetbbsguide.com/bbslist/` and then runs `import_bbslist.php` against the downloaded ZIP. The generated filename uses the current month and year in `ibbsMMYY.zip` format, such as `ibbs0526.zip` for May 2026.

```bash
# Download the current month's archive and import it
php scripts/dlimport_bbslist.php

# Download and parse without writing to the database
php scripts/dlimport_bbslist.php --dry-run

# Download a specific archive filename
php scripts/dlimport_bbslist.php --file=ibbs0526.zip

# Download a specific month/year quietly for cron
php scripts/dlimport_bbslist.php --month=05 --year=2026 --quiet
```

Options:
- `--month=MM` - Month to download (`01`-`12`); defaults to the current month
- `--year=YYYY` - Year to download; defaults to the current year
- `--file=NAME` - Specific archive filename, e.g. `ibbs0526.zip`
- `--dry-run` - Download and pass `--dry-run` to `import_bbslist.php`
- `--quiet` - Suppress normal output except errors
- `--help, -h` - Show usage

Downloaded archives are stored in `data/bbslist/`.

Cron example:

```cron
0 4 1 * * cd /path/to/binkterm && /usr/bin/php scripts/dlimport_bbslist.php --quiet
```

### Import an Existing ZIP

```bash
# Import from a ZIP file
php scripts/import_bbslist.php /path/to/bbslist.zip

# Preview rows without writing to the database
php scripts/import_bbslist.php /path/to/bbslist.zip --dry-run

# Suppress per-row output (summary still printed)
php scripts/import_bbslist.php /path/to/bbslist.zip --quiet
```

Options:
- `--dry-run` — Parse and display rows without writing to the database
- `--quiet` — Suppress per-row output (summary still printed)
- `--source=<tag>` — Source tag stored on imported entries (default: `telnet_bbs_guide`)
- `--help, -h` — Show usage

The ZIP must contain a file named `bbslist.csv` (case-insensitive). Expected CSV columns:

| Column | Stored as |
|---|---|
| `bbsName` | `name` |
| `bbsSysop` | `sysop` |
| `TelnetAddress` | `telnet_host` |
| `bbsPort` | `telnet_port` |
| `sshPort` | `ssh_port` |
| `WebAddress` | `website` |
| `location` | `location` |
| `software` | `software` |
| `newLogin` | _(not stored)_ |
| `Modem` | _(not stored)_ |

Exit codes: `0` = success, `1` = error (missing file, bad ZIP, no CSV found, database error).

### How Imports Handle Entries You've Edited Locally

Each import is a merge, not a replacement. The script matches incoming entries against what's already in the BBS Directory and updates them in place rather than wiping and re-adding everything. Here's what that means for data you've touched:

**Entries marked as local (`is_local`) are never touched.** If you've flagged a BBS as a local entry — for example, your own system — the importer skips it completely, every time.

**If the import file leaves a field blank, your existing value is kept.** The importer only writes a field when the incoming CSV actually has something in it. An empty sysop name in the CSV, for instance, will not blank out a sysop name you added yourself.

**If the import file has a value for a field, it overwrites yours.** There is no "local wins" logic for regular entries. If you corrected a telnet address and the next import has a different one, the import wins. The same applies to most text fields (name, sysop, location, website, software).

**Coordinates are always recalculated on import** and cannot be protected by editing them manually. They are derived from the location string, so if you want different coordinates, change the location field instead.

**The one partial exception: the `source` field.** If a record was marked as manually added (`source = manual`), that flag is preserved across imports even when other fields get updated. This is an internal marker rather than a data-protection mechanism — it does not prevent the data itself from being overwritten.

**The safest way to protect a BBS entry from ever being changed by an import is to mark it as local** via the BBS Directory admin interface. Everything else is fair game for the next import that has a value for that field.

### File Area Rule Automation

You can trigger this script automatically whenever a matching ZIP arrives in a file area by adding a rule to `config/filearea_rules.json`. The example below matches the [Telnet BBS Guide](https://www.telnetbbsguide.com/) distribution format (`IBBS0426.ZIP`, etc.):

```json
"BBSLISTS@fidonet": [
  {
    "name": "Telnet Guide BBS List",
    "enabled": true,
    "pattern": "/^IBBS\\d{4}\\.ZIP$/i",
    "script": "php %basedir%/scripts/import_bbslist.php %filepath%",
    "timeout": 600,
    "success_action": "keep",
    "fail_action": "keep+notify"
  }
]
```

## Auto Feed Poster

Checks active auto feed sources (RSS/Atom and Bluesky) and posts new items to their configured echo areas. A single feed can fan out to multiple areas, and each posted copy uses the feed's configured poster name. See [Auto Feed](Autofeed.md) for full setup and configuration details.

Each posted item normally uses the article title as its subject. If a feed has **Include Feed Name in Subject** enabled in **Admin -> Auto Feed**, the script posts subjects in the form `[feed_name] article title` before applying the 72-character FTN subject limit.

```bash
# Check all active feeds
php scripts/rss_poster.php

# Check a specific feed by ID
php scripts/rss_poster.php --feed-id=3

# Force a check even if the feed was recently checked
php scripts/rss_poster.php --force

# Show detailed output
php scripts/rss_poster.php --verbose
```

| Flag | Description |
|---|---|
| `--feed-id=N` | Check only the feed with this database ID. |
| `--force` | Bypass the 5-minute per-feed rate-limit window. |
| `--verbose` | Print item titles and post results to stdout. |
| `--help` | Show usage information. |

Typical cron setup:

```cron
*/30 * * * * www-data php /path/to/binkterm-php/scripts/rss_poster.php >> /path/to/binkterm-php/data/logs/auto_feed.log 2>&1
```

## Admin Client

Sends commands to the running admin daemon from the command line.

```bash
php scripts/admin_client.php process-packets
php scripts/admin_client.php binkp-poll 1:153/149
```

## RLogin Synchronet Service Client

Reference `pre_login_command` helper for RLogin doors configured with the **Synchronet with BinktermPHP Service** BBS type (see [RLoginDoors.md](RLoginDoors.md)). Called automatically by the door launch flow — not normally run manually. It connects to the companion [binktermphp-synchronet](https://github.com/awehttam/binktermphp-synchronet) `services.ini` service over a one-shot JSON-over-TCP protocol to provision or sync the remote account before the rlogin connection is made.

```bash
php scripts/synchronet_add_user.php <user_name> <real_name> <user_number>
```

Reads connection details from `config/rlogin_synchronet_service.json` (copy `config/rlogin_synchronet_service.json.example` to get started):

```json
{
    "host": "127.0.0.1",
    "port": 24512,
    "secret": "changeme",
    "timeout": 5,
    "rlogin_host": "127.0.0.1",
    "rlogin_port": 513
}
```

`rlogin_host`/`rlogin_port` are only used by the **Import from Synchronet** admin feature (see [RLoginDoors.md](RLoginDoors.md)), not by this script itself.

On success it prints `{"remote_username":"..."}` to stdout and exits `0`. On failure it prints an error to stderr and exits `1`, which aborts the door launch.

## Door Data Sync
Copies a DOS door's player scores into the `/games` Top Scores leaderboard, using the parser named by `data_parser` in the door's `dosdoor.jsn`:

```bash
php scripts/door_data_sync.php LORD
```

Players are matched to BBS users by the real name stored in the game record (against username or real name); unmatched or ambiguous players are skipped. A row is added only when a player's score has changed. The bridge runs this automatically when a door exits; set `DOSDOOR_PHP_PATH` in `.env` if `php` is not on the bridge's PATH. See `docs/DOSDoors.md`.

## Door User Setup
Prepares the operating system to run native doors as dedicated unprivileged users, for the Sudo and Socket launch modes (see `docs/NativeDoors.md`, Launch Modes). Run it as root:

```bash
sudo scripts/setup_door_user.sh sudo --door syncdoom --user door_syncdoom
sudo scripts/setup_door_user.sh systemd --door syncdoom --door bbslinknative=door_bbs --web-user www-data
scripts/setup_door_user.sh systemd --door syncdoom --dry-run
```

The first argument is the mode: `sudo` installs a sudoers rule (checked with `visudo -c` before it is installed), `systemd` creates a socket-activated launcher unit pair per door user, and `supervisor` writes a supervisor program per door user (this is what the Docker image uses). `--door ID` names a door directory under `native-doors/doors/`; add `--user NAME` after it, or write `ID=NAME`, to choose the account (default `door_<id>`). Other options: `--app-user` (the user the door bridge runs as; default the owner of `.env`), `--web-user` (added to each door group so the admin interface can still edit door files), `--doors-group`, `--install-dir`, `--socket-dir`, `--node`, `--supervisor-dir` and `--dry-run`, which prints every change without making any.

By default the script creates the accounts and groups, adds the bridge user (and the web user, if given) to each door group, and installs the sudoers rule or launcher units. It does not change the ownership or mode of any file; you arrange file permissions yourself. The door user must be able to write its own `data/users/<id>/<door>` directory, which the bridge checks before each launch. To keep a door away from your secrets, also make sure it cannot read `.env` or `config/`; the bridge does not check this. Add `--apply-permissions` to have the script do it: it takes world access away from `.env`, `config/` and `data/`, sets the per-door directory layout, and confirms that each door user cannot read `.env`, `config/binkp.json` or `data/`. That assumes the web server and the bridge share a group that owns those files, as the Docker image does (the Docker image passes the flag); on an install that relies on world access it locks the web server out. It is safe to run again, and never deletes anything. After it runs, set the Launch Mode for each door in **Admin → Native Doors**.
