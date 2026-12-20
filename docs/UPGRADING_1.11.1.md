# Upgrading to 1.11.1

Make sure you have a current backup of your database and files before upgrading.

## Table of Contents

- [Summary of Changes](#summary-of-changes)
- [BinkP Sessions](#binkp-sessions)
- [Upgrade Instructions](#upgrade-instructions)
  - [From Git](#from-git)
  - [Using the Installer](#using-the-installer)

## Summary of Changes

### BinkP Sessions

- Active BinkP sessions older than 6 hours are now marked as failed automatically, so orphaned entries no longer stay in the **Active BinkP Sessions** list on the admin dashboard.

---

## BinkP Sessions

The admin dashboard and the BinkP sessions page list sessions whose status is `active`. When a BinkP server process is restarted or killed mid-session, its log entry can remain `active`. Orphaned entries were previously detected only by checking whether the recorded process ID was still running, and a process ID reused by an unrelated process made an orphaned entry look alive indefinitely. Any session still marked `active` after 6 hours is now treated as orphaned and marked `failed`, regardless of its process ID.

## Upgrade Instructions

### From Git

```bash
git pull
php scripts/setup.php
scripts/restart_daemons.sh
```

### Using the Installer

Download the latest installer from the [BinktermPHP website](https://lovelybits.org/binktermphp) and run it. The installer handles file replacement, runs setup, and restarts all daemons automatically — no manual steps required.
