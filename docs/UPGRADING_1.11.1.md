# Upgrading to 1.11.1

Make sure you have a current backup of your database and files before upgrading.

## Table of Contents

- [Summary of Changes](#summary-of-changes)
- [BinkP Sessions](#binkp-sessions)
- [Dependency Updates](#dependency-updates)
- [BBS Directory Website Links](#bbs-directory-website-links)
- [Upgrade Instructions](#upgrade-instructions)
  - [From Git](#from-git)
  - [Using the Installer](#using-the-installer)

## Summary of Changes

### BinkP Sessions

- Active BinkP sessions older than 6 hours are now marked as failed automatically, so orphaned entries no longer stay in the **Active BinkP Sessions** list on the admin dashboard.
- The BinkP server now enforces its read timeout explicitly. Connections that opened a socket and never sent anything could previously leave a server child process blocked indefinitely; they are now dropped and logged as failed after the configured BinkP timeout (300 seconds by default).
- When a remote system refuses a BinkP handshake with a busy or error message (for example "Too many servers"), BinktermPHP no longer sends that same message back to the remote. The failed session is still logged.

### Dependencies

- Newer releases of PHPMailer, Twig and PHPUnit are now required, because earlier releases have published security advisories. Git installations must update these packages with Composer.

### BBS Directory

- Website addresses entered without a prefix such as `http://` now link to the external site.

---

## BinkP Sessions

The admin dashboard and the BinkP sessions page list sessions whose status is `active`. When a BinkP server process is restarted or killed mid-session, its log entry can remain `active`. Orphaned entries were previously detected only by checking whether the recorded process ID was still running, and a process ID reused by an unrelated process made an orphaned entry look alive indefinitely. Any session still marked `active` after 6 hours is now treated as orphaned and marked `failed`, regardless of its process ID.

Separately, a peer that connected and then sent nothing could leave the forked BinkP handler process blocked indefinitely: after the BinkP timeout expired, the handshake failure diagnostics peeked at the socket in blocking mode, which never returns when the peer has sent nothing. The diagnostics now peek only when data is pending, and frame reads wait for data with an explicit timeout equal to the configured BinkP timeout. Handler processes already stuck from before the upgrade exit when the BinkP server is restarted.

Previously, when a remote mailer ended the handshake with a busy (`M_BSY`) or error (`M_ERR`) message, the outgoing session answered with an `M_ERR` repeating the remote's own message. The remote already knows why it refused the session, so the echo was redundant and made logs misleading. An `M_ERR` is now sent only for handshake failures that BinktermPHP detects itself, such as an authentication failure.

## Dependency Updates

The minimum versions of three Composer packages have been raised to releases without known security advisories:

- PHPMailer, used to send email: 7.4, up from 6.8. Composer also refuses to install the older releases on a fresh dependency resolution, which made Docker image builds fail.
- Twig, used to render web pages: 3.32.1, up from 3.7.
- PHPUnit, used only for development tests: 10.5.62, up from 10.0.

On a Git installation, run `composer update phpmailer/phpmailer twig/twig phpunit/phpunit -W` before `php scripts/setup.php`. List all three packages: Composer cannot update only some of them while the lock file holds older versions of the others. The `-W` option lets Composer also update the packages they depend on. The setup script does not install or update Composer packages. Docker installations get the new versions when the image is rebuilt.

## BBS Directory Website Links

A BBS Directory entry whose website was stored as a bare hostname, such as `bbs.example.com`, produced a link relative to your own site. BinktermPHP now adds `http://` to a website address that does not start with `http://`, `https://`, `ftp://`, `gopher://`, `gemini://`, `telnet://`, `ssh://` or `mailto:`. This applies to existing entries when they are displayed, and to entries as they are saved or imported.

## Upgrade Instructions

### From Git

```bash
git pull
composer update phpmailer/phpmailer twig/twig phpunit/phpunit -W
php scripts/setup.php
scripts/restart_daemons.sh
```

### Using the Installer

Download the latest installer from the [BinktermPHP website](https://lovelybits.org/binktermphp) and run it. The installer handles file replacement, runs setup, and restarts all daemons automatically — no manual steps required.
